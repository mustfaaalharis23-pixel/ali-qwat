<?php

return [
    'label' => 'Color set',
    'plural_label' => 'Color sets',
    'navigation_label' => 'Color sets',
    'hint' => 'A ready set of packet colors: how many pieces of each color are in one packet, adding up to a whole packet (:sizes). In a purchase invoice, pick it to fill the line\'s colors at once.',

    'fields' => [
        'name' => 'Set name',
        'colors' => 'Colors',
        'pieces' => 'Pieces',
        'packet' => 'Packet',
    ],

    'packet' => 'Packet of :pieces pcs',
    'pieces_of' => ':pieces of :packet pcs',

    'validation' => [
        'must_fill_a_packet' => 'The pieces of the colors (:pieces) must make a whole packet (:sizes).',
    ],
];
