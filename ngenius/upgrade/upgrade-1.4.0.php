<?php

/*
 * Copyright (c) 2026 Network International LLC (www.network.ae)
 *
 * Released under the MIT License. See the LICENSE file.
 */

/**
 * Upgrade script for ngenius module version 1.4.0.
 *
 * Adds KSA payment metadata columns to ning_online_payment:
 *   - is_saudi_payment_enabled  (TINYINT(1), nullable)
 *   - is_samsung_pay_v2         (TINYINT(1), nullable)
 *   - masked_virtual_pan        (VARCHAR(255), nullable)
 */
function upgrade_module_1_4_0($module): bool
{
    $table   = _DB_PREFIX_ . 'ning_online_payment';
    $db      = Db::getInstance();
    $success = true;

    $columnsToAdd = [
        'is_saudi_payment_enabled' => "TINYINT(1) DEFAULT NULL COMMENT 'Is Saudi Payment Enabled'",
        'is_samsung_pay_v2'        => "TINYINT(1) DEFAULT NULL COMMENT 'Is Samsung Pay V2'",
        'masked_virtual_pan'       => "VARCHAR(255) DEFAULT NULL COMMENT 'Masked Virtual Pan'",
    ];

    foreach ($columnsToAdd as $column => $definition) {
        $exists = $db->executeS(
            "SELECT COUNT(*) AS cnt
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME   = '" . pSQL($table) . "'
               AND COLUMN_NAME  = '" . pSQL($column) . "'"
        );

        if (isset($exists[0]['cnt']) && (int) $exists[0]['cnt'] === 0) {
            $success &= (bool) $db->execute(
                "ALTER TABLE `" . pSQL($table) . "`
                 ADD COLUMN `" . pSQL($column) . "` " . $definition
            );
        }
    }

    return (bool) $success;
}
