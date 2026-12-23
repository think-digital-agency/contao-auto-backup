<?php

use ThinkDigital\ContaoAutoBackup\Backend\DropboxModule;

$GLOBALS['BE_MOD']['system']['auto_backup'] = [
    'callback' => DropboxModule::class,
];
