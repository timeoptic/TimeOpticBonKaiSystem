<?php

declare(strict_types=1);

/**
 * ใบสั่งตัด RX ที่เปิดจากเคสแล้วยังไม่ได้บันทึกเข้าออเดอร์ — ยืนยันขั้นขายไม่ได้
 *
 * เหตุการณ์จริง CASE-2026-00559: เปิดใบแล้วกดยืนยันขั้นขายเลย ใบค้างในคลังโดยไม่ผูกกับเคส
 */

group('ออเดอร์ — ใบสั่งตัด RX ที่ยังไม่ได้บันทึก');

test('rxUnsaved: ใบค้าง · บันทึกแล้ว · ใบเก่ากว่าที่ผูกไว้ · ยกเลิก', function () {
    rollback(function (Tx $q) {
        $cust = $q->run("INSERT INTO customers (first_name, last_name) VALUES ('ทดสอบ', 'ใบค้าง')")['insertId'];
        $case = $q->run("INSERT INTO cases (case_code, customer_id) VALUES ('CASE-T-UNSAVED', ?)", $cust)['insertId'];
        $rx = function () use ($q, $case): int {
            $log = rxGoneOrder($q);
            $q->run("UPDATE rx_orders SET case_id = ?, eye_side = 'left' WHERE log_id = ?", $case, $log);
            return $log;
        };
        eq(rxUnsaved($case), [], 'ไม่มีใบ');
        $a = $rx();
        eq(rxUnsaved($case), ['RX-TEST-0001'], 'ยังไม่มีออเดอร์');
        $oid = $q->run('INSERT INTO custom_orders (customer_id, case_id, lens_l_rx_id) VALUES (?,?,?)', $cust, $case, $a)['insertId'];
        eq(rxUnsaved($case), [], 'บันทึกแล้ว');
        $b = $rx();
        eq(count(rxUnsaved($case)), 1, 'เปิดใบใหม่แทน ยังไม่บันทึก');
        $q->run('UPDATE custom_orders SET lens_l_rx_id = ? WHERE id = ?', $b, $oid);
        eq(rxUnsaved($case), [], 'ใบเก่ากว่าที่ผูกไว้ไม่นับ');
        $q->run('UPDATE custom_orders SET lens_l_rx_id = NULL WHERE id = ?', $oid);
        eq(count(rxUnsaved($case)) > 0, true, 'ช่องว่างแต่มีใบค้าง');
        $q->run('UPDATE rx_orders SET cancelled_at = NOW() WHERE case_id = ?', $case);
        eq(rxUnsaved($case), [], 'ยกเลิกแล้ว');
    });
});
