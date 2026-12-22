<?php

declare(strict_types=1);

use Optic\Db;
use Optic\Roles;
use Optic\Service\IssueRequests;
use Optic\Service\Rx;

/**
 * เปิดใบ RX ขวาและซ้ายในครั้งเดียว (ร้านขอ 22 ธ.ค. 2026)
 */

group('ใบสั่งตัด RX · เปิดสองข้างพร้อมกัน');

function eyesActor(): int
{
    return (int) Db::value('SELECT MIN(id) FROM admins');
}

/** @return array<string,mixed> */
function eyeRow(string $side, array $more = []): array
{
    static $tag = null;
    $tag ??= strtoupper(bin2hex(random_bytes(3)));
    return [
        'eye_side' => $side, 'brand' => 'TST', 'lens_model' => "EYES$tag", 'lens_design' => 'Single',
        'sph' => '-4.50', 'cyl' => '-1.50', 'axis' => '13', 'sale_price' => '550', 'note' => "งาน $tag",
        ...$more,
    ];
}

test('สองข้าง = สองใบ เลขต่อกัน ค่าสายตาของใครของมัน ขวาก่อนซ้าย', function () {
    withRollback(function () {
        $out = Rx::orderEyes(
            [eyeRow('left', ['sph' => '-2.75', 'cyl' => '-2.00', 'axis' => '174']), eyeRow('right')],
            [Roles::OWNER],
            eyesActor(),
        );
        eq(count($out), 2, 'สองใบ');
        $n = array_map(static fn(array $o): int => (int) substr($o['referenceDoc'], -4), $out);
        eq($n[1], $n[0] + 1, 'คนละเลข ต่อกัน');
        $r = Db::one('SELECT * FROM rx_orders WHERE log_id = ?', [$out[0]['id']]);
        $l = Db::one('SELECT * FROM rx_orders WHERE log_id = ?', [$out[1]['id']]);
        eq([$r['eye_side'], (float) $r['sph'], (float) $r['cyl'], (int) $r['axis']], ['right', -4.5, -1.5, 13], 'ขวา');
        eq([$l['eye_side'], (float) $l['sph'], (float) $l['cyl'], (int) $l['axis']], ['left', -2.75, -2.0, 174], 'ซ้าย');
    });
});

test('สั่งข้างเดียวได้ · ไม่มีข้าง ข้างซ้ำ ไม่มี SPH หรือมี CYL ไม่มี AX ไม่รับ', function () {
    withRollback(function () {
        $go = static fn(mixed $eyes) => Rx::orderEyes($eyes, [Roles::OWNER], eyesActor());
        eq(count($go([eyeRow('left')])), 1, 'ข้างเดียว');
        eq(count($go([eyeRow('left', ['cyl' => '0.00', 'axis' => null])])), 1, 'CYL ศูนย์ไม่ต้องมี AX');
        throwsReason('bad_eyes', static fn() => $go([]), 'ไม่มีข้าง');
        throwsReason('bad_eyes', static fn() => $go([eyeRow('left'), eyeRow('left')]), 'ข้างซ้ำ');
        throwsReason('missing_sph', static fn() => $go([eyeRow('right', ['sph' => ''])]), 'ไม่มี SPH');
        throwsReason('missing_axis', static fn() => $go([eyeRow('right', ['axis' => ''])]), 'ไม่มี AX');
    });
});

test('ข้างซ้ายไม่ผ่าน ใบข้างขวาไม่ค้างอยู่', function () {
    $count = static fn(): int => (int) Db::value("SELECT COUNT(*) FROM inventory_logs WHERE action_type = 'RX_ORDER'");
    $was = $count();
    // ผ่าน checkEyes แต่ล้มใน order() ของข้างที่สอง — ใช้ทรานแซกชันจริงของ orderEyes ไม่ห่อ withRollback
    throwsReason('missing_field', static fn() => Rx::orderEyes(
        [eyeRow('right'), eyeRow('left', ['brand' => '', 'lens_model' => '', 'lens_design' => ''])],
        [Roles::OWNER],
        eyesActor(),
    ), 'ซ้ายไม่มีเลนส์');
    eq($count(), $was, 'ไม่มีใบค้าง');
});

test('คำขอจากสาขา: ส่งครั้งเดียวได้สองคำขอ ข้างละใบ', function () {
    withRollback(function () {
        $branch = (int) Db::value('SELECT id FROM branches WHERE is_active = 1 AND id <> 5335 ORDER BY id LIMIT 1');
        $who = ['id' => eyesActor(), 'roles' => [Roles::BRANCH]];
        $out = IssueRequests::createEyes(['branch_id' => $branch, 'eyes' => [
            eyeRow('right'), eyeRow('left', ['sph' => '-2.75', 'axis' => '174']),
        ]], $who);
        eq(array_map(static fn(array $r): string => $r['kind'] . $r['body']['eye_side'] . $r['body']['sph'], $out),
            ['rxright-4.50', 'rxleft-2.75'], 'สองคำขอ');
        throwsReason('missing_axis', static fn() => IssueRequests::createEyes(
            ['branch_id' => $branch, 'eyes' => [eyeRow('right', ['axis' => null])]], $who), 'ตรวจตั้งแต่ตอนส่ง');
    });
});
