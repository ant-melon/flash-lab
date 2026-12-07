<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| 校验错误提示（简体中文）
|--------------------------------------------------------------------------
|
| 这份语言包的作用：让 ValidationException 的 message 与字段级 errors
| 都输出中文，与项目里其他提示（"课程不存在"、"你已经选过这门课了"）
| 保持同一种语气。
|
| 生效方式：
|   APP_LOCALE=zh_CN，Laravel 会优先加载 lang/zh_CN/validation.php，
|   找不到的 key 再回退到 vendor 的 en 语言包。
|
| 翻译口径（刻意与项目现有文案统一）：
|   1. 不用「您」，用「你」——现有文案是「你已经选过这门课了」；
|   2. 句尾不加句号——现有业务提示都不带标点；
|   3. 「字段」二字省略，直接说「用户ID不能为空」，
|      比「用户ID字段不能为空」更短更自然；
|      冒号占位符与中文之间不留空格——项目现有文案（"课程不存在"）
|      也是纯中文无空格，保持一致；
|   4. :attribute的具体名称由下方 attributes 段映射，
|      避免出现「user id」这种下划线自动转空格的生硬英文。
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | 通用规则
    |--------------------------------------------------------------------------
    */

    'accepted'   => '必须接受:attribute',
    'accepted_if' => '当:other为:value时，必须接受:attribute',
    'active_url' => ':attribute不是有效的 URL',
    'after'      => ':attribute必须晚于:date',
    'after_or_equal' => ':attribute必须晚于或等于:date',
    'alpha'      => ':attribute只能包含字母',
    'alpha_dash' => ':attribute只能包含字母、数字、短横线和下划线',
    'alpha_num'  => ':attribute只能包含字母和数字',
    'any_of'     => ':attribute无效',
    'array'      => ':attribute必须是数组',
    'ascii'      => ':attribute只能包含单字节的字母、数字和符号',
    'before'     => ':attribute必须早于:date',
    'before_or_equal' => ':attribute必须早于或等于:date',

    'between' => [
        'array'   => ':attribute只能有:min到:max项',
        'file'    => ':attribute必须在:min到:max KB 之间',
        'numeric' => ':attribute必须在:min到:max之间',
        'string'  => ':attribute长度必须在:min到:max个字符之间',
    ],

    'boolean'    => ':attribute必须为 true 或 false',
    'can'        => ':attribute含有未授权的值',
    'confirmed'  => ':attribute两次输入不一致',
    'contains'   => ':attribute缺少必填的值',
    'current_password' => '密码不正确',
    'date'       => ':attribute不是有效日期',
    'date_equals' => ':attribute必须等于:date',
    'date_format' => ':attribute必须符合格式:format',
    'decimal'    => ':attribute必须有:decimal位小数',
    'declined'   => '必须拒绝:attribute',
    'declined_if' => '当:other为:value时，必须拒绝:attribute',
    'different'  => ':attribute和:other不能相同',
    'digits'     => ':attribute必须是:digits位数字',
    'digits_between' => ':attribute必须是:min到:max位数字',
    'dimensions' => ':attribute图片尺寸不合法',
    'distinct'   => ':attribute存在重复值',
    'doesnt_contain' => ':attribute不能包含以下任意内容：:values',
    'doesnt_end_with' => ':attribute不能以以下任意内容结尾：:values',
    'doesnt_start_with' => ':attribute不能以以下任意内容开头：:values',
    'email'      => ':attribute不是有效的邮箱地址',
    'encoding'   => ':attribute必须使用:encoding编码',
    'ends_with'  => ':attribute必须以以下任意内容结尾：:values',
    'enum'       => '所选的:attribute无效',
    'exists'     => '所选的:attribute不存在',
    'extensions' => ':attribute的扩展名必须是：:values',
    'file'       => ':attribute必须是文件',
    'filled'     => ':attribute不能为空',

    'gt' => [
        'array'   => ':attribute必须多于:value项',
        'file'    => ':attribute必须大于:value KB',
        'numeric' => ':attribute必须大于:value',
        'string'  => ':attribute长度必须大于:value个字符',
    ],

    'gte' => [
        'array'   => ':attribute必须有:value项或更多',
        'file'    => ':attribute必须大于或等于:value KB',
        'numeric' => ':attribute必须大于或等于:value',
        'string'  => ':attribute长度必须大于或等于:value个字符',
    ],

    'hex_color'  => ':attribute不是有效的十六进制颜色',
    'image'      => ':attribute必须是图片',
    'in'         => '所选的:attribute无效',
    'in_array'   => ':attribute必须存在于:other中',
    'in_array_keys' => ':attribute至少要包含以下任意一个键：:values',
    'integer'    => ':attribute必须是整数',
    'ip'         => ':attribute不是有效的 IP 地址',
    'ipv4'       => ':attribute不是有效的 IPv4 地址',
    'ipv6'       => ':attribute不是有效的 IPv6 地址',
    'json'       => ':attribute不是有效的 JSON 字符串',
    'list'       => ':attribute必须是列表',
    'lowercase'  => ':attribute必须是小写',

    'lt' => [
        'array'   => ':attribute必须少于:value项',
        'file'    => ':attribute必须小于:value KB',
        'numeric' => ':attribute必须小于:value',
        'string'  => ':attribute长度必须小于:value个字符',
    ],

    'lte' => [
        'array'   => ':attribute不能多于:value项',
        'file'    => ':attribute必须小于或等于:value KB',
        'numeric' => ':attribute必须小于或等于:value',
        'string'  => ':attribute长度必须小于或等于:value个字符',
    ],

    'mac_address' => ':attribute不是有效的 MAC 地址',

    'max' => [
        'array'   => ':attribute不能多于:max项',
        'file'    => ':attribute不能大于:max KB',
        'numeric' => ':attribute不能大于:max',
        'string'  => ':attribute长度不能超过:max个字符',
    ],

    'max_digits' => ':attribute不能超过:max位数字',
    'mimes'      => ':attribute的文件类型必须是：:values',
    'mimetypes'  => ':attribute的文件类型必须是：:values',

    'min' => [
        'array'   => ':attribute至少有:min项',
        'file'    => ':attribute不能小于:min KB',
        'numeric' => ':attribute不能小于:min',
        'string'  => ':attribute长度不能少于:min个字符',
    ],

    'min_digits' => ':attribute不能少于:min位数字',
    'missing'    => ':attribute必须不存在',
    'missing_if' => '当:other为:value时，:attribute必须不存在',
    'missing_unless' => '除非:other为:value，否则:attribute必须不存在',
    'missing_with'   => '当:values存在时，:attribute必须不存在',
    'missing_with_all' => '当:values都存在时，:attribute必须不存在',
    'multiple_of'    => ':attribute必须是:value的倍数',
    'not_in'         => '所选的:attribute无效',
    'not_regex'      => ':attribute格式不合法',
    'numeric'        => ':attribute必须是数字',

    'password' => [
        'letters' => ':attribute必须包含至少一个字母',
        'mixed'   => ':attribute必须同时包含大写和小写字母',
        'numbers' => ':attribute必须包含至少一个数字',
        'symbols' => ':attribute必须包含至少一个符号',
        'uncompromised' => ':attribute已出现在数据泄漏中，请更换',
    ],

    'present'    => ':attribute必须存在',
    'present_if' => '当:other为:value时，:attribute必须存在',
    'present_unless' => '除非:other为:value，否则:attribute必须存在',
    'present_with'   => '当:values存在时，:attribute必须存在',
    'present_with_all' => '当:values都存在时，:attribute必须存在',
    'prohibited'        => '不允许传入:attribute',
    'prohibited_if'     => '当:other为:value时，不允许传入:attribute',
    'prohibited_if_accepted' => '当:other被接受时，不允许传入:attribute',
    'prohibited_if_declined' => '当:other被拒绝时，不允许传入:attribute',
    'prohibited_unless' => '除非:other在:values中，否则不允许传入:attribute',
    'prohibits'         => ':attribute存在时不允许传入:other',
    'regex'             => ':attribute格式不合法',
    'required'          => ':attribute不能为空',
    'required_array_keys' => ':attribute必须包含以下键：:values',
    'required_if'       => '当:other为:value时，:attribute不能为空',
    'required_if_accepted' => '当:other被接受时，:attribute不能为空',
    'required_if_declined' => '当:other被拒绝时，:attribute不能为空',
    'required_unless'   => '除非:other在:values中，否则:attribute不能为空',
    'required_with'     => '当:values存在时，:attribute不能为空',
    'required_with_all' => '当:values都存在时，:attribute不能为空',
    'required_without'  => '当:values不存在时，:attribute不能为空',
    'required_without_all' => '当:values都不存在时，:attribute不能为空',
    'same'              => ':attribute和:other必须相同',

    'size' => [
        'array'   => ':attribute必须包含:size项',
        'file'    => ':attribute必须是:size KB',
        'numeric' => ':attribute必须是:size',
        'string'  => ':attribute长度必须是:size个字符',
    ],

    'starts_with' => ':attribute必须以以下任意内容开头：:values',
    'string'      => ':attribute必须是字符串',
    'timezone'    => ':attribute不是有效的时区',
    'unique'      => ':attribute已存在',
    'uploaded'    => ':attribute上传失败',
    'uppercase'   => ':attribute必须是大写',
    'url'         => ':attribute不是有效的 URL',
    'ulid'        => ':attribute不是有效的 ULID',
    'uuid'        => ':attribute不是有效的 UUID',

    /*
    |--------------------------------------------------------------------------
    | 自定义提示（按「字段.规则」覆盖上面的通用文案）
    |--------------------------------------------------------------------------
    |
    | 只在这里放「通用模板表达不出业务含义」的场景。
    | 例：course_id 不存在时，说「课程不存在」比「所选的课程 ID 不存在」
    | 更贴近用户在页面上的实际感受。
    |
    */

    'custom' => [
        'course_id' => [
            'exists' => '课程不存在',
        ],
        'user_id' => [
            'exists' => '用户不存在',
        ],
        'progress_percent' => [
            'max' => '学习进度不能大于100',
            'min' => '学习进度不能小于0',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 字段名映射
    |--------------------------------------------------------------------------
    |
    | 不映射的话，:attribute会取字段名并把下划线转成空格，
    | 中文语境下就是「user id 不能为空」这种夹生表述。
    |
    */

    'attributes' => [
        'user_id'          => '用户ID',
        'course_id'        => '课程ID',
        'chapter_id'       => '章节ID',
        'progress_percent' => '学习进度',
        'last_position'    => '播放位置',
        'ebook_id'         => '电子书ID',
        'id'               => 'ID',
        'email'            => '邮箱',
        'password'         => '密码',
        'name'             => '名称',
        'title'            => '标题',
    ],

];
