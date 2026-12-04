<?php

declare(strict_types=1);

/**
 * ประเภทบัตรของการรับเงินด้วย Credit Card (ร้านขอ 4 ธ.ค. 2026)
 *
 *   1. Credit Card ต้องมีประเภทบัตร · ไม่รู้ให้เลือก PENDING · รหัสที่ไม่รู้จักไม่รับ
 *   2. วิธีอื่นทิ้งประเภทบัตรที่ติดมาเสมอ
 *   3. ยอดเงินไม่ขยับเพราะประเภทบัตร
 *   4. แก้ประเภทบัตรย้อนหลังได้ (แอดมิน) และลงบันทึกค่าเก่า → ค่าใหม่
 *   5. รายการบัตรเก่าที่ไม่มีประเภท แก้ช่องอื่นได้ตามปกติ
 *
 * ของทดสอบทุกชิ้นอยู่ในทรานแซกชันที่ roll back เสมอ
 */

group('ประเภทบัตรของการรับเงิน');

function ctFixtures(Tx $q, float $price = 5000): array
{
    $tag   = bin2hex(random_bytes(3));
    $cust  = (int) $q->run('INSERT INTO customers (first_name, last_name) VALUES (?, ?)', 'ทดสอบ', "บัตร-$tag")['insertId'];
    $emp   = (int) $q->run('INSERT INTO employees (employee_name, active) VALUES (?, 1)', "คนรับเงิน-$tag")['insertId'];
    $case  = (int) $q->run('INSERT INTO cases (case_code, customer_id) VALUES (?, ?)', "TEST-CARD-$tag", $cust)['insertId'];
    $order = (int) $q->run(
        'INSERT INTO custom_orders (customer_id, case_id, order_date, total_price, discount, deposit, appointment_date)
         VALUES (?, ?, NOW(), ?, 0, 0, ?)',
        $cust, $case, $price, date('Y-m-d', strtotime('+3 days'))
    )['insertId'];
    return ['case' => $case, 'order' => $order, 'emp' => $emp];
}

function ctPost(array $f, array $extra = []): array
{
    return Router::dispatch('POST', '/api/payments', [], $extra + [
        'case_id'     => $f['case'],
        'order_id'    => $f['order'],
        'kind'        => 'deposit',
        'amount'      => 1000,
        'method'      => 'Credit Card',
        'received_by' => $f['emp'],
    ]);
}

/** @return array{status:?int,reason:?string} */
function ctError(callable $fn): array
{
    try {
        $fn();
    } catch (HttpError $e) {
        return ['status' => $e->status, 'reason' => $e->payload['reason'] ?? null];
    }
    return ['status' => null, 'reason' => null];
}

function ctAsOwner(callable $fn): mixed
{
    StockModule::boot();
    $r = Db::get(
        "SELECT a.id, a.username, a.display_name, a.employee_id
           FROM admins a JOIN admin_roles r ON r.admin_id = a.id
          WHERE r.role = 'owner' AND a.is_active = 1 LIMIT 1"
    );
    if (!$r) {
        failTest('ไม่มีบัญชี owner ในฐาน');
    }
    $roles = \Optic\Auth::rolesOf((int) $r['id']);
    return \Optic\Auth::as([
        'id' => (int) $r['id'], 'username' => $r['username'], 'displayName' => $r['display_name'],
        'roles' => $roles, 'perms' => \Optic\Roles::permsOf($roles),
        'employeeId' => $r['employee_id'] === null ? null : (int) $r['employee_id'],
    ], $fn);
}

test('Credit Card ไม่เลือกประเภทบัตร บันทึกไม่ได้', function () {
    rollback(function (Tx $q) {
        $f = ctFixtures($q);
        eq(ctError(fn() => ctPost($f))['reason'], 'card_type_required', 'ไม่ส่งประเภทบัตร');
        eq(ctError(fn() => ctPost($f, ['card_type' => '']))['reason'], 'card_type_required', 'ส่งค่าว่าง');
        eq(ctError(fn() => ctPost($f, ['card_type' => 'VISA']))['status'], 400, 'รหัสที่ไม่มีในรายการ');
    });
});

test('Credit Card + ประเภทบัตร บันทึกได้ ยอดเงินเท่าเดิม', function () {
    rollback(function (Tx $q) {
        $f   = ctFixtures($q);
        $row = ctPost($f, ['card_type' => 'VISA_DOM_PREMIUM']);
        eq([$row['method'], $row['card_type'], (float) $row['amount']], ['Credit Card', 'VISA_DOM_PREMIUM', 1000.0], 'แถวที่บันทึก');
        $p = ctPost($f, ['card_type' => 'PENDING', 'amount' => 500, 'confirm_duplicate' => 1]);
        eq($p['card_type'], 'PENDING', 'ไม่ทราบประเภทบัตร');
        eq((float) caseDetail($f['case'])['paid'], 1500.0, 'ยอดรับแล้ว');
    });
});

test('วิธีอื่นไม่เก็บประเภทบัตรที่ติดมา', function () {
    rollback(function (Tx $q) {
        $f = ctFixtures($q);
        foreach (['Cash', 'BBL', 'ThungNgern'] as $i => $m) {
            $row = ctPost($f, ['method' => $m, 'card_type' => 'JCB', 'amount' => 100 + $i]);
            eq($row['card_type'], null, $m);
        }
    });
});

test('แก้ประเภทบัตรย้อนหลัง — เก็บค่าใหม่ และลงบันทึกค่าเก่า → ค่าใหม่', function () {
    rollback(function (Tx $q) {
        $f   = ctFixtures($q);
        $row = ctPost($f, ['card_type' => 'PENDING']);
        $put = fn(array $b) => ctAsOwner(fn() => Router::dispatch('PUT', "/api/payments/{$row['id']}", [], $b + [
            'amount' => 1000, 'kind' => 'deposit', 'method' => 'Credit Card',
            'received_by' => $f['emp'], 'paid_at' => $row['paid_at'], 'reason' => 'ตรวจสลิปแล้ว',
        ]));
        eq($put(['card_type' => 'AMEX'])['card_type'], 'AMEX', 'ค่าใหม่');
        $ev = Db::get(
            "SELECT note, payload FROM case_events WHERE case_id = ? AND action = 'payment_edited' ORDER BY id DESC LIMIT 1",
            $f['case']
        );
        ok(str_contains((string) $ev['note'], 'ประเภทบัตร ไม่ทราบประเภทบัตร (Pending Verification) → American Express'), 'ข้อความในไทม์ไลน์: ' . $ev['note']);
        $pl = json_decode((string) $ev['payload'], true);
        eq([$pl['before']['card_type'], $pl['after']['card_type']], ['PENDING', 'AMEX'], 'payload ก่อน/หลัง');
        eq(ctError(fn() => $put(['card_type' => '']))['reason'], 'card_type_required', 'ล้างประเภทบัตรของรายการบัตรไม่ได้');
        eq($put(['method' => 'Cash', 'card_type' => 'AMEX'])['card_type'], null, 'เปลี่ยนเป็นเงินสด ล้างประเภทบัตร');
    });
});

test('รายการบัตรเก่าที่ไม่มีประเภท แก้ช่องอื่นได้ · เปลี่ยนวิธีมาเป็นบัตรต้องเลือกประเภท', function () {
    rollback(function (Tx $q) {
        $f   = ctFixtures($q);
        $old = (int) $q->run(
            "INSERT INTO payments (case_id, order_id, kind, method, amount, received_by, paid_at)
             VALUES (?, ?, 'deposit', 'Credit Card', 800, ?, NOW())",
            $f['case'], $f['order'], $f['emp']
        )['insertId'];
        $paidAt = Db::get('SELECT paid_at FROM payments WHERE id = ?', $old)['paid_at'];
        $base   = ['amount' => 800, 'kind' => 'deposit', 'received_by' => $f['emp'], 'paid_at' => $paidAt, 'reason' => 'ทดสอบ'];
        $row = ctAsOwner(fn() => Router::dispatch('PUT', "/api/payments/$old", [], $base + ['method' => 'Credit Card', 'reference' => 'APPR-1']));
        eq([$row['reference'], $row['card_type']], ['APPR-1', null], 'แก้อ้างอิงได้ ประเภทยังว่าง');

        $cash = (int) $q->run(
            "INSERT INTO payments (case_id, order_id, kind, method, amount, received_by, paid_at)
             VALUES (?, ?, 'partial', 'Cash', 300, ?, NOW())",
            $f['case'], $f['order'], $f['emp']
        )['insertId'];
        $paidAt = Db::get('SELECT paid_at FROM payments WHERE id = ?', $cash)['paid_at'];
        $base   = ['amount' => 300, 'kind' => 'partial', 'received_by' => $f['emp'], 'paid_at' => $paidAt, 'reason' => 'ทดสอบ'];
        eq(ctError(fn() => ctAsOwner(fn() => Router::dispatch('PUT', "/api/payments/$cash", [], $base + ['method' => 'Credit Card'])))['reason'],
            'card_type_required', 'เงินสด → บัตร โดยไม่เลือกประเภท');
    });
});
