<?php

declare(strict_types=1);

/**
 * Prescription Validation — เลนส์ที่เลือกในหน้าขาย เทียบกับ FINAL PRESCRIPTION ของเคส
 *
 * ส่วนแรกทดสอบตัวเทียบ (RxMatch::compare) ล้วน ๆ · ส่วนหลังยิง POST/PUT /api/orders และ
 * POST /api/orders/rx-check ตัวจริง ด้วยเลนส์สต็อกและใบสั่งตัด RX ที่สร้างในทรานแซกชันที่
 * roll back เสมอ
 */

group('Prescription Validation — ตัวเทียบ');

/** ตาข้างหนึ่งของ Final แบบที่ finalEye() อ่านจากแถว prescriptions */
function rxmEye(?string $sph, ?string $cyl = '', ?string $axis = '', ?string $add = ''): array
{
    return RxMatch::finalEye(['r_sphere' => $sph, 'r_cylinder' => $cyl, 'r_axis' => $axis, 'r_add' => $add], 'r');
}

function rxmStock(mixed $sph, mixed $cyl, mixed $add = null, string $design = 'Single Vision'): array
{
    return ['kind' => 'stock', 'ref' => 1, 'sph' => $sph, 'cyl' => $cyl, 'add' => $add, 'design' => $design];
}

function rxmRx(mixed $sph, mixed $cyl, mixed $axis, mixed $add = null): array
{
    return ['kind' => 'rx', 'ref' => 9, 'sph' => $sph, 'cyl' => $cyl, 'axis' => $axis, 'add' => $add];
}

function rxmDiffs(array $res): array
{
    return array_values(array_map(fn($r) => $r['field'], array_filter($res['rows'], fn($r) => $r['diff'] === true)));
}

test('ค่าตรงกัน = match', function () {
    $r = RxMatch::compare(rxmEye('-1.25', '-0.50', '180'), 'Distance', rxmStock('-1.25', '-0.50'));
    eq($r['status'], 'match', 'สถานะ');
    eq(rxmDiffs($r), [], 'ไม่มีช่องที่ต่าง');
});

test('SPH ต่าง 0.25 = mismatch และชี้ช่องที่ต่าง', function () {
    $r = RxMatch::compare(rxmEye('-1.25', '-0.50', '180'), 'Distance', rxmStock('-1.50', '-0.50'));
    eq($r['status'], 'mismatch', 'สถานะ');
    eq(rxmDiffs($r), ['sph'], 'ช่องที่ต่าง');
});

test('CYL ว่างใน Final นับเป็น 0.00 (ร้านเลือก) และบอกไว้ใน notes', function () {
    $r = RxMatch::compare(rxmEye('+1.00', ''), 'Reading', rxmStock('+1.00', '0.00'));
    eq($r['status'], 'match', 'สถานะ');
    ok((bool) array_filter($r['notes'], fn($n) => str_contains($n, 'CYL')), 'มีหมายเหตุเรื่อง CYL ว่าง');
});

test('SPH ว่างใน Final = insufficient ไม่ใช่ match', function () {
    $r = RxMatch::compare(rxmEye(''), 'Distance', rxmStock('0.00', '0.00'));
    eq($r['status'], 'insufficient', 'สถานะ');
});

test('เลนส์ไม่มีข้อมูล SPH = insufficient', function () {
    $r = RxMatch::compare(rxmEye('-1.00'), 'Distance', rxmStock(null, '0.00'));
    eq($r['status'], 'insufficient', 'สถานะ');
});

test('ไม่มีใบ Final = insufficient', function () {
    $r = RxMatch::compare(null, null, rxmStock('-1.00', '0.00'));
    eq($r['status'], 'insufficient', 'สถานะ');
});

test('Transposition: Final plus-cyl ตรงกับเลนส์ minus-cyl', function () {
    /* +1.00 / +0.50 × 90  ≡  +1.50 / −0.50 × 180 */
    $r = RxMatch::compare(rxmEye('+1.00', '+0.50', '90'), 'Distance', rxmRx('+1.50', '-0.50', '180'));
    eq($r['status'], 'match', 'สถานะ');
    ok((bool) array_filter($r['notes'], fn($n) => str_contains($n, 'Transposition')), 'บอกว่าแปลงค่า');
});

test('Transposition: AXIS ผิดหลังแปลงยังจับได้', function () {
    $r = RxMatch::compare(rxmEye('+1.00', '+0.50', '90'), 'Distance', rxmRx('+1.50', '-0.50', '90'));
    eq($r['status'], 'mismatch', 'สถานะ');
    eq(rxmDiffs($r), ['axis'], 'ช่องที่ต่าง');
});

test('AXIS 0 กับ 180 คือแกนเดียวกัน', function () {
    $r = RxMatch::compare(rxmEye('-2.00', '-1.00', '180'), 'Distance', rxmRx('-2.00', '-1.00', '0'));
    eq($r['status'], 'match', 'สถานะ');
});

test('ใบสั่งตัดที่มีสายตาเอียงแต่ไม่มี AXIS = insufficient', function () {
    $r = RxMatch::compare(rxmEye('-2.00', '-1.00', '20'), 'Distance', rxmRx('-2.00', '-1.00', null));
    eq($r['status'], 'insufficient', 'สถานะ');
});

test('เลนส์สต็อกไม่เทียบ AXIS (ตัดตามแกนตอนประกอบ)', function () {
    $r = RxMatch::compare(rxmEye('-2.00', '-1.00', '20'), 'Distance', rxmStock('-2.00', '-1.00'));
    eq($r['status'], 'match', 'สถานะ');
});

test('Progressive: ADD ตรง = match · ต่าง = mismatch', function () {
    $ok = RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Progressive', rxmRx('+1.00', '0.00', null, '+2.00'));
    eq($ok['status'], 'match', 'ADD ตรง');
    $bad = RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Progressive', rxmRx('+1.00', '0.00', null, '+2.25'));
    eq(rxmDiffs($bad), ['add'], 'ADD ต่าง');
});

test('Progressive แต่เลือกเลนส์ชั้นเดียว (ไม่มี ADD) = mismatch ที่ ADD', function () {
    $r = RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Progressive', rxmStock('+1.00', '0.00'));
    eq($r['status'], 'mismatch', 'สถานะ');
    eq(rxmDiffs($r), ['add'], 'ช่องที่ต่าง');
});

test('Progressive แต่ Final ไม่มี ADD = insufficient', function () {
    $r = RxMatch::compare(rxmEye('+1.00'), 'Progressive', rxmRx('+1.00', '0.00', null, '+2.00'));
    eq($r['status'], 'insufficient', 'สถานะ');
});

test('Reading ใช้ SPH ตามที่เขียน — ADD ไม่ถูกบวก และเลนส์ชั้นเดียวไม่เทียบ ADD', function () {
    $r = RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Reading', rxmStock('+1.00', '0.00'));
    eq($r['status'], 'match', 'SPH ตามที่เขียน');
    $r2 = RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Reading', rxmStock('+3.00', '0.00'));
    eq($r2['status'], 'mismatch', 'SPH+ADD ไม่ใช่ค่าที่ถูก');
});

test('ลายนิ้วมือเปลี่ยนเมื่อค่า Final หรือเลนส์เปลี่ยน', function () {
    $a = RxMatch::compare(rxmEye('-1.00'), 'Distance', rxmStock('-1.25', '0.00'), 5);
    $b = RxMatch::compare(rxmEye('-1.00'), 'Distance', rxmStock('-1.25', '0.00'), 5);
    $c = RxMatch::compare(rxmEye('-0.75'), 'Distance', rxmStock('-1.25', '0.00'), 5);
    $d = RxMatch::compare(rxmEye('-1.00'), 'Distance', ['ref' => 2] + rxmStock('-1.25', '0.00'), 5);
    eq($a['fingerprint'], $b['fingerprint'], 'ค่าเดิม ลายนิ้วมือเดิม');
    ok($a['fingerprint'] !== $c['fingerprint'], 'แก้ Final แล้วเปลี่ยน');
    ok($a['fingerprint'] !== $d['fingerprint'], 'เปลี่ยนเลนส์แล้วเปลี่ยน');
});

test('สาขา: เลนส์ในรายการที่ระบุค่า เทียบแบบเลนส์สต็อก', function () {
    $lens = ['kind' => 'catalog', 'ref' => 3, 'sph' => '-2.00', 'cyl' => '-0.50', 'add' => null, 'to_final' => false, 'design' => 'Single Vision'];
    eq(RxMatch::compare(rxmEye('-2.00', '-0.50', '90'), 'Distance', $lens)['status'], 'match', 'ค่าตรง');
    eq(rxmDiffs(RxMatch::compare(rxmEye('-2.25', '-0.50', '90'), 'Distance', $lens)), ['sph'], 'SPH ต่าง');
});

test('สาขา: เลนส์ในรายการไม่ระบุค่า (สั่งตัดตาม Final) = match ถ้าชนิดเลนส์ตรง Test For', function () {
    $sv = ['kind' => 'catalog', 'ref' => 4, 'sph' => null, 'cyl' => null, 'add' => null, 'to_final' => true, 'design' => 'Single Vision'];
    eq(RxMatch::compare(rxmEye('-3.00', '-1.25', '20'), 'Distance', $sv)['status'], 'match', 'ชั้นเดียว + Distance');
    $r = RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Progressive', $sv);
    eq($r['status'], 'mismatch', 'ชั้นเดียว + Progressive');
    eq(rxmDiffs($r), ['add'], 'ต่างที่ ADD');
    $pal = ['kind' => 'catalog', 'ref' => 5, 'sph' => null, 'cyl' => null, 'add' => null, 'to_final' => true, 'design' => 'Progressive'];
    eq(RxMatch::compare(rxmEye('+1.00', '', '', '+2.00'), 'Progressive', $pal)['status'], 'match', 'Progressive + Progressive');
    eq(RxMatch::compare(rxmEye(''), 'Distance', $sv)['status'], 'insufficient', 'Final ไม่มี SPH ยังขึ้นตรวจไม่ได้');
});

group('Prescription Validation — ด่านบันทึกออเดอร์');

/** ลูกค้า + เคส + ใบ Final + เลนส์สต็อกสองรุ่น (ตรง / ไม่ตรง) + ใบสั่งตัด RX หนึ่งใบ */
function rxmFixtures(Tx $q, array $final = []): array
{
    $tag  = bin2hex(random_bytes(3));
    $cust = (int) $q->run('INSERT INTO customers (first_name, last_name) VALUES (?, ?)', 'ทดสอบ', "RxMatch-$tag")['insertId'];
    $case = (int) $q->run('INSERT INTO cases (case_code, customer_id) VALUES (?, ?)', "TEST-RXM-$tag", $cust)['insertId'];
    $f = $final + ['r_sphere' => '-1.00', 'r_cylinder' => '-0.50', 'r_axis' => '180', 'l_sphere' => '-1.25', 'l_cylinder' => '', 'l_axis' => '', 'test_for' => 'Distance'];
    $rx = (int) $q->run(
        "INSERT INTO prescriptions (case_id, customer_id, kind, test_date, test_for, r_sphere, r_cylinder, r_axis, l_sphere, l_cylinder, l_axis)
         VALUES (?, ?, 'final', NOW(), ?, ?, ?, ?, ?, ?, ?)",
        $case, $cust, $f['test_for'], $f['r_sphere'], $f['r_cylinder'], $f['r_axis'], $f['l_sphere'], $f['l_cylinder'], $f['l_axis']
    )['insertId'];
    $lot = function (string $sph, string $cyl) use ($q, $tag): int {
        $sku = "TRXM-$tag-" . str_replace(['+', '-', '.'], ['p', 'm', ''], "$sph$cyl");
        $pid = $q->run(
            'INSERT INTO products (sku, category_id, product_type, name, brand, base_selling_price, attributes)
             VALUES (?,?,?,?,?,?,?)',
            $sku, 31, 'Lens', "เลนส์ทดสอบ $sph/$cyl", 'G', '500.00',
            json_encode(['coating' => 'MC', 'lens_design' => 'Single Vision', 'lens_index' => '1.56', 'sph' => $sph, 'cyl' => $cyl])
        )['insertId'];
        return (int) $q->run(
            'INSERT INTO stock_lots (lot_number, product_id, initial_qty, remaining_qty, received_date) VALUES (?,?,?,?,CURDATE())',
            "LOT-$sku", $pid, 5, 5
        )['insertId'];
    };
    $rxProduct = $q->run(
        "INSERT INTO products (sku, category_id, product_type, name, base_selling_price, is_custom_made)
         VALUES (?, (SELECT id FROM categories WHERE code = 'Lens' LIMIT 1), 'Lens', ?, '0.00', 1)",
        "TRXM-RX-$tag", "เลนส์สั่งตัดทดสอบ $tag"
    )['insertId'];
    $rxLog = (int) $q->run(
        "INSERT INTO inventory_logs (product_id, action_type, quantity, reference_doc, created_by, created_by_kind, created_at)
         VALUES (?, 'RX_ORDER', -1, ?, (SELECT MIN(id) FROM admins), 'user', NOW())",
        $rxProduct, "RX-TEST-$tag"
    )['insertId'];
    $q->run('INSERT INTO rx_orders (log_id, sph, cyl, axis, add_power) VALUES (?,?,?,?,?)', $rxLog, '-1.00', '-0.50', 90, null);
    $emp = (int) ($q->get('SELECT id FROM employees ORDER BY id LIMIT 1')['id'] ?? 0);
    return [
        'cust' => $cust, 'case' => $case, 'rx' => $rx, 'emp' => $emp, 'rxLog' => $rxLog,
        'rOk' => $lot('-1.00', '-0.50'), 'lOk' => $lot('-1.25', '0.00'), 'bad' => $lot('-1.50', '-0.50'),
    ];
}

function rxmBody(array $f, array $extra = []): array
{
    return $extra + [
        'customer_id' => $f['cust'], 'case_id' => $f['case'],
        'frame_name' => 'oldframe', 'frame_type' => 'กรอบเจาะ', 'frame_price' => '0',
        'lens_od_price' => '500', 'lens_os_price' => '500',
    ];
}

/** @return array{status:int,reason:?string,data:array} */
function rxmFail(callable $fn): array
{
    try {
        $fn();
    } catch (HttpError $e) {
        return ['status' => $e->status, 'reason' => $e->payload['reason'] ?? null, 'data' => $e->payload];
    }
    return ['status' => 0, 'reason' => null, 'data' => []];
}

test('rx-check: คืนค่า Final อ้างอิง + ค่าตั้งต้นช่องค้นหา + ผลรายข้าง', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $res = Router::dispatch('POST', '/api/orders/rx-check', [], [
            'case_id' => $f['case'], 'r' => ['kind' => 'stock', 'ref' => $f['rOk']], 'l' => ['kind' => 'stock', 'ref' => $f['bad']],
        ]);
        eq($res['final']['id'], $f['rx'], 'ใบ Final ของเคส');
        eq($res['final']['r']['search'], ['sph' => '-1.00', 'cyl' => '-0.50', 'add' => ''], 'ค่าตั้งต้นช่องค้นหา R');
        eq($res['final']['l']['cyl'], null, 'CYL ที่ไม่ได้กรอกแสดงเป็นว่าง (ไม่เติม 0.00 ให้ดู)');
        eq($res['final']['l']['search']['cyl'], '0.00', 'แต่ค้นหาด้วย 0.00 ตามที่ร้านเลือก');
        eq($res['sides']['r']['status'], 'match', 'R ตรง');
        eq($res['sides']['l']['status'], 'mismatch', 'L ไม่ตรง');
    });
});

test('rx-check: ใบสั่งตัด RX อ่านค่าจาก rx_orders และเทียบ AXIS', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $res = Router::dispatch('POST', '/api/orders/rx-check', [], [
            'case_id' => $f['case'], 'r' => ['kind' => 'rx', 'ref' => $f['rxLog']],
        ]);
        eq($res['sides']['r']['status'], 'mismatch', 'AXIS 90 ไม่ตรงกับ 180');
        eq(rxmDiffs($res['sides']['r']), ['axis'], 'ต่างที่ AXIS');
    });
});

test('ค่าตรงทั้งสองข้าง บันทึกได้ และเก็บค่าอ้างอิง Final ไว้ใน rx_validations', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $o = Router::dispatch('POST', '/api/orders', [], rxmBody($f, ['lens_product_id' => $f['rOk'], 'right_lens_product_id' => $f['lOk']]));
        $rows = $q->all('SELECT side, status, final_prescription_id, final_values FROM rx_validations WHERE order_id = ? ORDER BY side', (int) $o['id']);
        eq(array_column($rows, 'status'), ['match', 'match'], 'บันทึกทั้งสองข้าง');
        eq((int) $rows[0]['final_prescription_id'], $f['rx'], 'อ้างใบ Final');
        eq(json_decode($rows[1]['final_values'], true)['sph'], '-1.00', 'ค่า Final ณ เวลาขาย (R)');
    });
});

test('ค่าไม่ตรงและยังไม่ยืนยัน — ระงับการบันทึก (409 rx_unconfirmed) ไม่มีออเดอร์เกิด', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $before = (int) $q->get('SELECT COUNT(*) n FROM custom_orders WHERE case_id = ?', $f['case'])['n'];
        $e = rxmFail(fn() => Router::dispatch('POST', '/api/orders', [], rxmBody($f, ['lens_product_id' => $f['bad']])));
        eq([$e['status'], $e['reason']], [409, 'rx_unconfirmed'], 'ถูกระงับ');
        eq($e['data']['sides'], ['r'], 'บอกข้างที่มีปัญหา');
        eq((int) $q->get('SELECT COUNT(*) n FROM custom_orders WHERE case_id = ?', $f['case'])['n'], $before, 'ไม่มีออเดอร์ใหม่');
    });
});

test('ยืนยันใช้ค่าอื่นพร้อมเหตุผล + ผู้อนุมัติ — บันทึกได้ และ Final ไม่ถูกแก้', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $chk = Router::dispatch('POST', '/api/orders/rx-check', [], ['case_id' => $f['case'], 'r' => ['kind' => 'stock', 'ref' => $f['bad']]]);
        $o = Router::dispatch('POST', '/api/orders', [], rxmBody($f, [
            'lens_product_id' => $f['bad'],
            'rx_confirm' => ['r' => ['fingerprint' => $chk['sides']['r']['fingerprint'], 'reason' => 'ลูกค้าขอค่าเดิม', 'approver_employee_id' => $f['emp']]],
        ]));
        $row = $q->get('SELECT * FROM rx_validations WHERE order_id = ? AND side = ?', (int) $o['id'], 'r');
        eq($row['status'], 'mismatch', 'สถานะที่บันทึก');
        eq($row['reason'], 'ลูกค้าขอค่าเดิม', 'เหตุผล');
        eq((int) $row['approver_employee_id'], $f['emp'], 'ผู้อนุมัติ');
        eq(json_decode($row['diffs'], true)[0]['field'] ?? null, 'sph', 'ค่าที่ต่าง');
        eq($q->get('SELECT r_sphere FROM prescriptions WHERE id = ?', $f['rx'])['r_sphere'], '-1.00', 'Final ไม่ถูกแก้');
        eq($o['rx_validations']['r']['reason'] ?? null, 'ลูกค้าขอค่าเดิม', 'orderDetail ส่งแถวยืนยันกลับไปให้หน้าขาย');
    });
});

test('ยืนยันแต่ไม่มีเหตุผล หรือไม่มีผู้อนุมัติ — 400', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $chk = Router::dispatch('POST', '/api/orders/rx-check', [], ['case_id' => $f['case'], 'r' => ['kind' => 'stock', 'ref' => $f['bad']]]);
        $fp = $chk['sides']['r']['fingerprint'];
        $e1 = rxmFail(fn() => Router::dispatch('POST', '/api/orders', [], rxmBody($f, [
            'lens_product_id' => $f['bad'], 'rx_confirm' => ['r' => ['fingerprint' => $fp, 'reason' => '  ', 'approver_employee_id' => $f['emp']]],
        ])));
        eq($e1['status'], 400, 'ไม่มีเหตุผล');
        $e2 = rxmFail(fn() => Router::dispatch('POST', '/api/orders', [], rxmBody($f, [
            'lens_product_id' => $f['bad'], 'rx_confirm' => ['r' => ['fingerprint' => $fp, 'reason' => 'x', 'approver_employee_id' => null]],
        ])));
        eq($e2['status'], 400, 'ไม่มีผู้อนุมัติ');
    });
});

test('การยืนยันที่ลายนิ้วมือไม่ตรง (เปลี่ยนเลนส์หลังยืนยัน) ใช้ไม่ได้', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $chk = Router::dispatch('POST', '/api/orders/rx-check', [], ['case_id' => $f['case'], 'l' => ['kind' => 'stock', 'ref' => $f['bad']]]);
        /* ยืนยันเลนส์ตัวหนึ่ง แล้วไปบันทึกด้วยอีกตัว */
        $e = rxmFail(fn() => Router::dispatch('POST', '/api/orders', [], rxmBody($f, [
            'right_lens_product_id' => $f['rOk'],
            'rx_confirm' => ['l' => ['fingerprint' => $chk['sides']['l']['fingerprint'], 'reason' => 'x', 'approver_employee_id' => $f['emp']]],
        ])));
        eq($e['reason'], 'rx_unconfirmed', 'ต้องยืนยันใหม่');
    });
});

test('แก้ Final หลังยืนยัน — บันทึกแก้ไขออเดอร์ต้องยืนยันใหม่ แม้ไม่ได้เปลี่ยนเลนส์', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $chk = Router::dispatch('POST', '/api/orders/rx-check', [], ['case_id' => $f['case'], 'r' => ['kind' => 'stock', 'ref' => $f['bad']]]);
        $body = rxmBody($f, ['lens_product_id' => $f['bad']]);
        $o = Router::dispatch('POST', '/api/orders', [], $body + [
            'rx_confirm' => ['r' => ['fingerprint' => $chk['sides']['r']['fingerprint'], 'reason' => 'x', 'approver_employee_id' => $f['emp']]],
        ]);
        /* บันทึกซ้ำโดยไม่มีอะไรเปลี่ยน — ผ่าน (ยืนยันไว้แล้ว) */
        Router::dispatch('PUT', '/api/orders/' . $o['id'], [], $body);
        /* แก้ Final */
        $q->run("UPDATE prescriptions SET r_sphere = '-1.75' WHERE id = ?", $f['rx']);
        $e = rxmFail(fn() => Router::dispatch('PUT', '/api/orders/' . $o['id'], [], $body));
        eq([$e['status'], $e['reason']], [409, 'rx_unconfirmed'], 'การยืนยันเดิมถูกยกเลิก');
    });
});

test('ออเดอร์ก่อนมีระบบนี้ (ไม่มีแถวยืนยัน) บันทึกแก้ไขได้ถ้าไม่ได้เปลี่ยนเลนส์', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $oid = (int) $q->run(
            "INSERT INTO custom_orders (customer_id, case_id, order_date, frame_name, frame_type, lens_product_id, total_price, discount)
             VALUES (?, ?, NOW(), 'oldframe', 'กรอบเจาะ', ?, 1000, 0)",
            $f['cust'], $f['case'], $f['bad']
        )['insertId'];
        Router::dispatch('PUT', "/api/orders/$oid", [], rxmBody($f, ['lens_product_id' => $f['bad']]));
        ok(true, 'ไม่ถูกระงับ');
        $e = rxmFail(fn() => Router::dispatch('PUT', "/api/orders/$oid", [], rxmBody($f, [
            'lens_product_id' => $f['bad'], 'right_lens_product_id' => $f['bad'],
        ])));
        eq($e['reason'], 'rx_unconfirmed', 'แต่ข้างที่เพิ่งเลือกใหม่ยังต้องยืนยัน');
    });
});

test('ออเดอร์ที่ไม่มีเคส (ไม่มี Final ให้อ้างอิง) ไม่ถูกตรวจ', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $body = rxmBody($f, ['lens_product_id' => $f['bad']]);
        unset($body['case_id']);
        $o = Router::dispatch('POST', '/api/orders', [], $body);
        ok((int) $o['id'] > 0, 'บันทึกได้');
    });
});

test('สาขา: ออเดอร์เลนส์จากรายการเลนส์ (lens_r_sku ไม่มีล็อต) ถูกตรวจและบันทึกเป็น catalog', function () {
    rollback(function (Tx $q) {
        $f = rxmFixtures($q);
        $tag = bin2hex(random_bytes(3));
        $cat = fn(string $code, ?string $sph, ?string $cyl) => (int) $q->run(
            'INSERT INTO lens_catalog (code, lens_name, lens_type, sph, cyl, selling_price) VALUES (?,?,?,?,?,?)',
            $code, "เลนส์รายการ $code", 'Single Vision', $sph, $cyl, '1000.00'
        )['insertId'];
        $free = $cat("TCAT-F-$tag", null, null);
        $bad  = $cat("TCAT-B-$tag", '-2.00', '0.00');
        $e = rxmFail(fn() => Router::dispatch('POST', '/api/orders', [], rxmBody($f, ['lens_r_sku' => "TCAT-B-$tag"])));
        eq([$e['status'], $e['reason']], [409, 'rx_unconfirmed'], 'ค่าในรายการไม่ตรง Final ถูกระงับ');
        $o = Router::dispatch('POST', '/api/orders', [], rxmBody($f, ['lens_r_sku' => "TCAT-F-$tag", 'lens_l_sku' => "TCAT-F-$tag"]));
        $rows = $q->all('SELECT side, lens_kind, lens_ref, status FROM rx_validations WHERE order_id = ? ORDER BY side', (int) $o['id']);
        eq(array_column($rows, 'lens_kind'), ['catalog', 'catalog'], 'ชนิด catalog');
        eq((int) $rows[0]['lens_ref'], $free, 'อ้างแถว lens_catalog');
        eq(array_column($rows, 'status'), ['match', 'match'], 'สั่งตัดตาม Final = ตรง');
        $chk = Router::dispatch('POST', '/api/orders/rx-check', [], ['case_id' => $f['case'], 'r' => ['kind' => 'catalog', 'ref' => $bad]]);
        eq($chk['sides']['r']['status'], 'mismatch', 'rx-check รับชนิด catalog');
    });
});
