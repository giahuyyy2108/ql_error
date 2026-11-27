START TRANSACTION;

INSERT INTO `rule` (`code`, `display_name`, `description`, `value_hint`, `requires_value`, `is_active`)
SELECT 'MULTI_VALUE', 'Trường nhiều giá trị',
       'Tách giá trị của trường theo các ký tự phân cách trước khi chạy các rule khác. Không tự sinh lỗi.',
       ';,|', 1, 1
WHERE NOT EXISTS (SELECT 1 FROM `rule` WHERE `code` = 'MULTI_VALUE');

INSERT INTO `xml_validation_rules`
    (`file_type`, `field_name`, `display_name`, `rule_type`, `rule_value`, `error_message`, `severity`, `is_active`)
SELECT legacy.file_type, 'MA_BENH_KT', 'Mã bệnh kèm theo - phân tách giá trị',
       'MULTI_VALUE', ';,|', 'Cấu hình trường nhiều giá trị', 'error', 1
FROM (SELECT 'XML1' AS file_type UNION ALL SELECT 'XML2') AS legacy
WHERE NOT EXISTS (
    SELECT 1 FROM `xml_validation_rules` AS existing
    WHERE existing.file_type = legacy.file_type AND existing.field_name = 'MA_BENH_KT'
      AND existing.rule_type = 'MULTI_VALUE'
);

UPDATE `xml_validation_rules`
SET rule_value = JSON_OBJECT('service_field', 'MA_DICH_VU', 'material_field', 'MA_VAT_TU',
    'package_field', field_name, 'service_display_name', 'Mã dịch vụ')
WHERE rule_type = 'VTYT_HAS_DVKT' AND (rule_value IS NULL OR TRIM(rule_value) = '');

UPDATE `xml_validation_rules`
SET rule_value = JSON_SET(rule_value, '$.message_fields', JSON_OBJECT('TEN_DICH_VU', 'TEN_DICH_VU'))
WHERE rule_type = 'CROSS_FILE_REQUIRED_BY_KEY' AND JSON_VALID(rule_value)
  AND JSON_CONTAINS_PATH(rule_value, 'one', '$.message_fields') = 0;

UPDATE `xml_validation_rules`
SET rule_value = JSON_MERGE_PATCH(
    JSON_OBJECT('min_century', 19, 'max_century', 23, 'base_century', 19,
                'century_step', 2, 'male_offset', 0, 'female_offset', 1), rule_value)
WHERE rule_type = 'CCCD_GENDER_CENTURY' AND JSON_VALID(rule_value);

UPDATE `rule` SET value_hint = '{"service_field":"MA_DICH_VU","material_field":"MA_VAT_TU","package_field":"GOI_VTYT","service_display_name":"Mã dịch vụ"}'
WHERE code = 'VTYT_HAS_DVKT';

UPDATE `rule` SET value_hint = '{"source_key":"MA_DICH_VU","when_match":{"file_type":"XML3","target_key":"MA_DICH_VU","field":"MA_NHOM","operator":"=","value":"2"},"message_fields":{"TEN_DICH_VU":"TEN_DICH_VU"},"error_when_source_missing":false}'
WHERE code = 'CROSS_FILE_REQUIRED_BY_KEY';

UPDATE `rule` SET value_hint = '{"birth_field":"NGAY_SINH","gender_field":"GIOI_TINH","male_values":["1"],"female_values":["2"],"cccd_start":3,"min_century":19,"max_century":23,"base_century":19,"century_step":2,"male_offset":0,"female_offset":1}'
WHERE code = 'CCCD_GENDER_CENTURY';

COMMIT;
