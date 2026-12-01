<?php

return [
    'label' => '颜色组合',
    'plural_label' => '颜色组合',
    'navigation_label' => '颜色组合',
    'hint' => '预设的包内颜色组合：每包中每种颜色的件数，合计为整包（:sizes）。在采购发票中选择它，即可一次填好明细行的颜色。',

    'fields' => [
        'name' => '组合名称',
        'colors' => '颜色',
        'pieces' => '件数',
        'packet' => '包',
    ],

    'packet' => '每包 :pieces 件',
    'pieces_of' => ':pieces / :packet 件',

    'validation' => [
        'must_fill_a_packet' => '颜色件数（:pieces）必须组成整包（:sizes）。',
    ],
];
