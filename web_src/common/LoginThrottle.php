<?php

final class LoginThrottle
{
    const MAX_ATTEMPTS = 5;
    const LOCK_SECONDS = 600;

    private $connection;

    public function __construct(mysqli $connection)
    {
        $this->connection = $connection;
    }

    public function authenticate(string $username, string $address, callable $verify): array
    {
        $ip = inet_pton($address);
        if ($ip === false) {
            throw new RuntimeException('Invalid client address.');
        }

        // Remove expired counters in bounded batches outside the authentication transaction.
        $this->connection->query('DELETE FROM login_rate_limits WHERE expires_at <= UNIX_TIMESTAMP() LIMIT 100');
        $this->connection->begin_transaction();
        try {
            $statement = $this->connection->prepare('INSERT INTO login_rate_limits (username, ip) VALUES (?, ?) ON DUPLICATE KEY UPDATE failures = failures');
            $statement->bind_param('ss', $username, $ip);
            $statement->execute();
            $statement->close();

            $statement = $this->connection->prepare('SELECT failures, expires_at FROM login_rate_limits WHERE username = ? AND ip = ? FOR UPDATE');
            $statement->bind_param('ss', $username, $ip);
            $statement->execute();
            $state = $statement->get_result()->fetch_assoc();
            $statement->close();

            $now = time();
            $failures = (int) $state['expires_at'] > $now ? (int) $state['failures'] : 0;
            if ($failures >= self::MAX_ATTEMPTS) {
                $result = ['user' => false, 'remaining' => 0, 'retry_after' => (int) $state['expires_at'] - $now];
            } else {
                $user = $verify();
                if ($user) {
                    $statement = $this->connection->prepare('DELETE FROM login_rate_limits WHERE username = ? AND ip = ?');
                    $statement->bind_param('ss', $username, $ip);
                    $statement->execute();
                    $statement->close();
                    $result = ['user' => $user, 'remaining' => self::MAX_ATTEMPTS, 'retry_after' => 0];
                } else {
                    $failures++;
                    $expiresAt = time() + self::LOCK_SECONDS;
                    $statement = $this->connection->prepare('UPDATE login_rate_limits SET failures = ?, expires_at = ? WHERE username = ? AND ip = ?');
                    $statement->bind_param('iiss', $failures, $expiresAt, $username, $ip);
                    $statement->execute();
                    $statement->close();
                    $remaining = self::MAX_ATTEMPTS - $failures;
                    $result = ['user' => false, 'remaining' => $remaining, 'retry_after' => $remaining === 0 ? self::LOCK_SECONDS : 0];
                }
            }

            $this->connection->commit();
            return $result;
        } catch (Throwable $exception) {
            $this->connection->rollback();
            throw $exception;
        }
    }
}
