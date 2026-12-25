<?php

declare(strict_types=1);

use Optic\Db;
use Optic\Roles;
use Optic\Service\Rx;

/**
 * ใบสั่งตัดที่เปิดจากหน้าเคสจำเคสของตัวเองตั้งแต่เปิด และข้างหนึ่งมีใบค้างได้ใบเดียว
 *
 * เหตุการณ์จริง: CASE-2026-00559 เปิดขั้นขายกลับมาแก้ 4 รอบ ได้ใบข้างซ้าย 4 ใบ
 * ใช้ตัวช่วยของ 73- จึงรันคู่กัน: `run.php rx-`
 */

group('ใบสั่งตัด RX · เปิดจากเคส ไม่เปิดซ้ำ');

/** เคสเปล่าที่ยังไม่มีออเดอร์ */
function openCase(): int
{
    Db::run('INSERT INTO customers (first_name, last_name) VALUES (?, ?)', ['ทดสอบ', 'ใบซ้ำ']);
    $customer = (int) Db::conn()->lastInsertId();
    Db::run('INSERT INTO cases (case_code, customer_id) VALUES (?, ?)', ['CASE-RXO-' . bin2hex(random_bytes(3)), $customer]);
    return (int) Db::conn()->lastInsertId();
}

/** @param array<string,mixed> $more */
function openRx(int $case, string $side, array $more = []): array
{
    return Rx::order(['sku' => arrivalLensSku(), 'case_id' => $case, 'eye_side' => $side] + $more, [Roles::OWNER], 1);
}

/** บันทึกออเดอร์: ช่องซ้ายชี้ใบนี้ */
function openLinkLeft(int $case, int $rx): void
{
    Db::run('DELETE FROM custom_orders WHERE case_id = ?', [$case]);
    Db::run(
        'INSERT INTO custom_orders (customer_id, case_id, lens_l_rx_id) SELECT customer_id, id, ? FROM cases WHERE id = ?',
        [$rx, $case],
    );
}

test('ยังไม่บันทึกออเดอร์ก็หาใบเจอ · เปิดซ้ำข้างเดิมไม่ได้ · อีกข้างและอีกเคสเปิดได้', function () {
    withRollback(function () {
        $case = openCase();
        eq(Rx::openForCase($case), ['right' => null, 'left' => null], 'เคสใหม่ยังไม่มีใบ');

        $a = openRx($case, 'left');
        $open = Rx::openForCase($case);
        eq([$open['left']['id'], $open['left']['referenceDoc'], $open['left']['linked'], $open['right']],
            [$a['id'], $a['referenceDoc'], false, null], 'ใบที่ค้าง');

        $before = (int) Db::value('SELECT COUNT(*) FROM rx_orders');
        throwsReason('rx_exists', fn() => openRx($case, 'left'), 'ข้างเดิมซ้ำ');
        eq((int) Db::value('SELECT COUNT(*) FROM rx_orders'), $before, 'ไม่มีใบเพิ่ม');

        openRx($case, 'right');
        openRx(openCase(), 'left');
        Rx::order(['sku' => arrivalLensSku(), 'eye_side' => 'left'], [Roles::OWNER], 1);
    });
});

test('ออเดอร์ผูกใบแล้ว: เปิดซ้ำไม่ได้ เว้นแต่คนขายกดล้างใบนั้น · ใบเก่าก่อนมี case_id ก็กัน', function () {
    withRollback(function () {
        $case = openCase();
        $old = Rx::order(['sku' => arrivalLensSku(), 'eye_side' => 'left'], [Roles::OWNER], 1);
        openLinkLeft($case, $old['id']);
        eq(Rx::openForCase($case)['left']['linked'], true, 'ผูกแล้ว');
        throwsReason('rx_exists', fn() => openRx($case, 'left'), 'มีใบผูกอยู่');

        $new = openRx($case, 'left', ['dropped_id' => $old['id']]);
        $open = Rx::openForCase($case)['left'];
        eq([$open['id'], $open['linked']], [$new['id'], false], 'ใบใหม่ชนะ รอบันทึก');
        throwsReason('rx_exists', fn() => openRx($case, 'left', ['dropped_id' => $old['id']]), 'ล้างใบเดียวเปิดได้ใบเดียว');

        /* บันทึกแล้ว แต่ใบเดิมยกเลิกไม่สำเร็จ (มีราคาแล้ว) — ใบเก่ากว่าต้องไม่กลับมาแทน */
        openLinkLeft($case, $new['id']);
        eq(Rx::openForCase($case)['left']['id'], $new['id'], 'ใบที่บันทึกชนะใบเก่า');
    });
});

test('ยกเลิกหรือเจียร์เสียแล้วเปิดใหม่ได้ · ใบแทนเจียร์เสียยังรู้เคส', function () {
    withRollback(function () {
        $case = openCase();
        Rx::remove(openRx($case, 'left')['id'], [], [Roles::OWNER], 1);
        $a = openRx($case, 'left');
        $re = Rx::scrap($a['id'], ['scrap_by' => 'ก', 'reorder' => true], [Roles::OWNER], 1)['replacement'];
        eq(Rx::openForCase($case)['left']['id'], $re['id'], 'ใบแทนเป็นใบที่ค้าง');
        Rx::scrap($re['id'], ['scrap_by' => 'ก'], [Roles::OWNER], 1);
        eq(Rx::openForCase($case)['left'], null, 'เสียแล้วไม่ค้าง');
        openRx($case, 'left');
    });
});

test('หน้าใบสั่ง RX ค้นด้วยเลขเคสเจอใบที่ยังไม่บันทึกเข้าออเดอร์ และไม่ขึ้นซ้ำหลังบันทึก', function () {
    withRollback(function () {
        $case = openCase();
        $code = (string) Db::value('SELECT case_code FROM cases WHERE id = ?', [$case]);
        $a = openRx($case, 'left');
        $find = fn() => array_map(fn($r) => [$r['id'], $r['caseCode']], Rx::orders($code, false, 1, 50, true)['rows']);
        eq($find(), [[$a['id'], $code]], 'ก่อนบันทึก');
        openLinkLeft($case, $a['id']);
        eq($find(), [[$a['id'], $code]], 'หลังบันทึก');
    });
});

test('เปิดจากเคสต้องบอกข้างตา และเคสต้องมีจริง', function () {
    withRollback(function () {
        throwsReason('bad_eye_side', fn() => Rx::order(['sku' => arrivalLensSku(), 'case_id' => openCase()], [Roles::OWNER], 1), 'ไม่มีข้าง');
        throwsReason('bad_case', fn() => openRx(2147483000, 'left'), 'ไม่มีเคส');
    });
});
