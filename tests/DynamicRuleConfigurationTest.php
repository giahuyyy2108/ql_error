<?php

require_once dirname(__DIR__) . '/web_src/common/XmlRulesValidator.php';

function dynamicRule($type, $field, $config, $file = 'XML1', $message = 'Invalid {value}')
{
    return array('id' => 1, 'file_type' => $file, 'field_name' => $field,
        'display_name' => $field, 'rule_type' => $type,
        'rule_value' => is_array($config) ? json_encode($config) : $config,
        'error_message' => $message, 'is_active' => 1);
}

function dynamicValidate($files, $rules, $lookup = null)
{
    $list = array();
    foreach ($files as $type => $content) {
        $list[] = array('LOAIHOSO' => $type, 'NOIDUNGFILE' => $content);
    }
    return XmlRulesValidator::validate(array('DANHSACHHOSO' => array(
        'HOSO' => array(array('FILEHOSO' => $list)))), $rules, null, $lookup);
}

function dynamicSame($expected, $actual)
{
    if ($expected !== $actual) {
        throw new RuntimeException(var_export($expected, true) . ' != ' . var_export($actual, true));
    }
}

$rules = array(dynamicRule('MULTI_VALUE', 'CUSTOM_CODES', '|:'),
    dynamicRule('MAX_ITEMS', 'CUSTOM_CODES', '2'));
$result = dynamicValidate(array('XML1' => array('CUSTOM_CODES' => 'A| B:C')), $rules);
dynamicSame(1, $result[0]['error_count']);
dynamicSame(3, $result[0]['errors'][0]['item_count']);
dynamicSame('CUSTOM_CODES', $result[0]['errors'][0]['path']);
$rules[0]['is_active'] = 0;
$result = dynamicValidate(array('XML1' => array('CUSTOM_CODES' => 'A| B:C')), $rules);
dynamicSame(0, $result[0]['error_count']);

$rules = array(dynamicRule('VTYT_HAS_DVKT', 'PACKAGE', array('service_field' => 'SERVICE',
    'material_field' => 'MATERIAL', 'package_field' => 'PACKAGE', 'service_display_name' => 'Service')));
$result = dynamicValidate(array('XML1' => array('ROWS' => array(
    array('SERVICE' => 'A', 'MATERIAL' => '', 'PACKAGE' => 'P'),
    array('SERVICE' => 'B', 'MATERIAL' => 'M', 'PACKAGE' => 'P')))), $rules);
dynamicSame(1, $result[0]['error_count']);
dynamicSame('ROWS[1].SERVICE', $result[0]['errors'][0]['path']);
dynamicSame('SERVICE', $result[0]['errors'][0]['field_name']);

$rules = array(dynamicRule('CROSS_FILE_REQUIRED_BY_KEY', 'RESULT', array('source_key' => 'CODE',
    'when_match' => array('file_type' => 'XML2', 'target_key' => 'ID', 'field' => 'FLAG', 'value' => 'Y'),
    'message_fields' => array('LABEL' => 'NAME')), 'XML1', 'Missing {LABEL}'));
$result = dynamicValidate(array('XML1' => array('ROWS' => array(array('CODE' => 'X'))),
    'XML2' => array('ROWS' => array(array('ID' => 'X', 'FLAG' => 'Y', 'NAME' => 'Example')))), $rules);
dynamicSame(1, $result[0]['error_count']);
dynamicSame('ROWS[0].RESULT', $result[0]['errors'][0]['path']);
dynamicSame('Missing Example', $result[0]['errors'][0]['message']);

$rules = array(dynamicRule('CCCD_GENDER_CENTURY', 'ID', array('birth_field' => 'BIRTH',
    'gender_field' => 'GENDER', 'male_values' => array('M'), 'base_century' => 20,
    'male_offset' => 4, 'min_century' => 20, 'max_century' => 21)));
$result = dynamicValidate(array('XML1' => array('ID' => '123456789012', 'BIRTH' => '20000101', 'GENDER' => 'M')), $rules);
dynamicSame(0, $result[0]['error_count']);
$result = dynamicValidate(array('XML1' => array('ID' => '123056789012', 'BIRTH' => '20000101', 'GENDER' => 'M')), $rules);
dynamicSame(1, $result[0]['error_count']);

$rules = array(dynamicRule('SEQUENTIAL_FORMULA', 'AMOUNT', array('group_field' => 'GROUP',
    'order_field' => 'ORDER', 'amount_field' => 'AMOUNT', 'group_value' => 'X',
    'first_value' => 100, 'next_percent' => 50)));
$result = dynamicValidate(array('XML1' => array('ROWS' => array(
    array('GROUP' => 'X', 'ORDER' => '1', 'AMOUNT' => '100'),
    array('GROUP' => 'X', 'ORDER' => '2', 'AMOUNT' => '60')))), $rules);
dynamicSame(1, $result[0]['error_count']);
dynamicSame('ROWS[1].AMOUNT', $result[0]['errors'][0]['path']);

$lookup = new class {
    public function exists($value, $config) { return $value === 'X'; }
};
$rules = array(dynamicRule('TABLE_MATCH_REQUIRED', 'CUSTOM_RESULT', array('source_field' => 'CODE',
    'table' => 'example', 'column' => 'code')));
$result = dynamicValidate(array('XML1' => array('CODE' => 'X')), $rules, $lookup);
dynamicSame(1, $result[0]['error_count']);
dynamicSame('CUSTOM_RESULT', $result[0]['errors'][0]['path']);
$result = dynamicValidate(array('XML1' => array('ROWS' => array(array('CODE' => 'X')))), $rules, $lookup);
dynamicSame(1, $result[0]['error_count']);
dynamicSame('ROWS[0].CUSTOM_RESULT', $result[0]['errors'][0]['path']);

echo "DynamicRuleConfigurationTest: OK\n";
