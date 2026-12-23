<?php

use Contao\DC_Table;

$GLOBALS['TL_DCA']['tl_tda_auto_backup'] = [
    'config' => [
        'dataContainer' => DC_Table::class,
        'closed' => true,
        'notEditable' => true,
        'notDeletable' => true,
        'sql' => [
            'keys' => [
                'id' => 'primary',
            ],
        ],
    ],
    'fields' => [
        'id' => [
            'sql' => 'int(10) unsigned NOT NULL auto_increment',
        ],
        'tstamp' => [
            'sql' => 'int(10) unsigned NOT NULL default 0',
        ],
        'appKey' => [
            'sql' => "varchar(64) NOT NULL default ''",
        ],
        'token' => [
            'sql' => 'text NULL',
        ],
        'account' => [
            'sql' => "varchar(255) NOT NULL default ''",
        ],
        'folder' => [
            'sql' => "varchar(255) NOT NULL default ''",
        ],
        'email' => [
            'sql' => 'varchar(255) NULL',
        ],
        'language' => [
            'sql' => "varchar(5) NOT NULL default ''",
        ],
    ],
];
