<?php
/**
 * สร้างตาราง rx_validations (Prescription Validation) — รันครั้งเดียวตอน deploy
 *
 *   php api/cli/rx-validation-migrate.php
 *
 * สร้างตารางใหม่ตารางเดียว ไม่แตะตารางอื่น · รันซ้ำได้ (มีแล้วไม่ทำอะไร)
 */
declare(strict_types=1);

$config = require __DIR__ . '/../config.php';
require __DIR__ . '/../core/Http.php';
require __DIR__ . '/../core/Db.php';
require __DIR__ . '/../core/Helpers.php';
require __DIR__ . '/../services/Migrate.php';

Db::configure($config['db']);
$changed = Migrate::rxValidation();
echo $changed ? 'สร้างแล้ว: ' . implode(', ', $changed) . "\n" : "มีตาราง rx_validations อยู่แล้ว\n";
