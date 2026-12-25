<?php
/**
 * Per-process state for the 6-process case workflow.
 *
 * The case's own `status` column stays what it always was — one status at a
 * time, the thing the board and the reports read. This file adds the second,
 * orthogonal axis the shop actually works in: each of the 6 processes carries
 * its own status, so "ขาย" can be เสร็จแล้ว while "วัดสายตา" has not started.
 *
 * A process's status is only ever changed by an explicit action here
 * (start / complete / reopen / state) — never as a side effect of opening a
 * tab. A row is written lazily: a case with no rows still reports sensible
 * statuses, derived from the data it already has (see processDerived()).
 */
declare(strict_types=1);

/* Bewell: ใบเบิกเลนส์ — บันทึกการใช้เลนส์ / ยกเลิกเมื่อออเดอร์หรือเคสถูกยกเลิก (ไม่พึ่งลำดับโหลด routes/lens.php) */
require_once __DIR__ . '/../services/LensRequisition.php';

/** canonical order — matches case_statuses.stage_group, so the board agrees */
const CASE_PROCESSES = ['reception', 'exam', 'sales', 'payment', 'centering', 'delivery'];

/**
 * Processes whose "เริ่ม/เสร็จ" action is gated by more than their own form
 * being filled in. Only ส่งมอบ is: there is nothing to hand a customer until
 * the sale has said what they are collecting.
 */
const GATED_PROCESSES = ['delivery'];

/**
 * ขั้นตอนของเคสใบนี้ ตามประเภทงานของมัน
 *
 * เคสตรวจสายตาอย่างเดียวมีแค่ รับลูกค้า → วัดสายตา · พอวัดสายตาเป็นขั้นสุดท้าย
 * ของรายการ การยืนยันผลวัดจะทำให้ advanceCaseStatus() ไม่เหลือขั้นถัดไป แล้วเคส
 * ก็ปิดตัวเองผ่าน setStatus() (ซึ่งเซ็ต closed_at ให้เมื่อสถานะปลายทาง is_terminal)
 * — ไม่ต้องมีปุ่มปิดเคสแยก และไม่ต้องเพิ่มกลไกใหม่
 *
 * ประเภทที่ไม่รู้จักคืนครบ 6 ขั้นเสมอ ดู Lookups::CASE_TYPE_PROCESSES
 */
function processesFor(?string $caseType): array
{
    $key = trim((string) $caseType);
    return Lookups::CASE_TYPE_PROCESSES[$key] ?? CASE_PROCESSES;
}

/** ขั้นตอนของเคสจากแถวเคส (อ่าน case_type ให้เอง) */
function caseProcessList(array $c): array
{
    return processesFor($c['case_type'] ?? null);
}

/**
 * ขั้นตอนนี้เป็นของเคสใบนี้จริงไหม
 *
 * หน้าเว็บไม่แสดงปุ่มของขั้นที่เคสไม่มีอยู่แล้ว แต่ API เป็นด่านจริง — ไม่งั้นลิงก์เก่า
 * หรือการยิงตรงจะสร้างแถว case_processes ของขั้น "ขาย" ให้เคสตรวจสายตาได้ ทั้งที่
 * เคสนั้นไม่มีขั้นขาย แล้วกระดานกับรายงานจะนับเคสใบนั้นผิดไปตลอด
 *
 * เคสที่ไม่มีอยู่จริงปล่อยผ่านด่านนี้ไป ให้ caseDetail() เป็นคนตอบ 404 ตามเดิม
 * ลำดับข้อความผิดพลาดจะได้ไม่เปลี่ยนจากของเดิม
 */
function assertProcessOfCase(int $caseId, string $process): string
{
    $row = Db::get('SELECT case_type FROM cases WHERE id = ?', $caseId);
    if ($row && !in_array($process, processesFor($row['case_type'] ?? null), true)) {
        bad("เคสประเภท \"" . ($row['case_type'] ?: 'ไม่ระบุ') . "\" ไม่มีขั้นตอนนี้");
    }
    return $process;
}

function assertProcess(string $p): string
{
    if (!in_array($p, CASE_PROCESSES, true)) {
        bad("ไม่รู้จักขั้นตอน \"$p\"");
    }
    return $p;
}

/**
 * ออเดอร์นี้มีเลนส์หรือยัง — ชื่อเลนส์รวม หรือชื่อแยกข้างขวา/ซ้ายช่องใดช่องหนึ่ง
 *
 * เลนส์สั่งตัด RX ถูกเก็บที่ชื่อแยกข้าง (lens_r_name / lens_l_name) และ lens_name
 * อาจว่าง · เดิมอ่านแค่ lens_name เคสที่สั่งเลนส์ RX ครบสองข้างจึงขึ้น "ยังขาด: เลนส์"
 * (เคส 10460, 11 ก.ย. 2026) · เกณฑ์เดียวกันต้องตรงกับ SQL ใน caseStageMap()
 */
function orderHasLens(array $order): bool
{
    foreach (['lens_name', 'lens_r_name', 'lens_l_name'] as $k) {
        if (!empty($order[$k])) {
            return true;
        }
    }
    return false;
}

/**
 * What each process still needs before it can be marked "เสร็จแล้ว".
 * Returns process => string[] (empty array = ready to complete).
 */
function processMissing(array $c): array
{
    $order   = $c['order'] ?? null;
    $rx      = $c['prescriptions'] ?? [];
    $ce      = $c['centering'] ?? null;
    $dlv     = $c['delivery'] ?? null;
    $balance = $c['balance'];

    $hasFinalRx = false;
    foreach ($rx as $r) {
        if (($r['kind'] ?? '') === 'final' || !empty($r['confirmed_at'])) {
            $hasFinalRx = true;
            break;
        }
    }

    $m = [];

    $m['reception'] = array_values(array_filter([
        empty($c['customer_id']) ? 'ข้อมูลลูกค้า' : null,
        empty($c['received_by']) ? 'พนักงานผู้รับเรื่อง' : null,
    ]));

    $m['exam'] = $hasFinalRx ? [] : ['ค่าสายตาที่ยืนยันแล้ว'];

    /* ราคาไม่ใช่เงื่อนไขของขั้นขาย — ราคา 0 (เคลม/ไม่คิดเงิน) ยืนยันขายได้เลย ขั้นขายมาก่อนขั้นชำระเงิน
       จะรอรับเงิน 0 บาทก่อนไม่ได้ (ร้านขอ 15 ก.ย. 2026 เคส 10459) · ขั้นชำระเงินยังต้องมีรายการรับเงิน
       · เกณฑ์เดียวกับ caseStageMap() */
    $m['sales'] = array_values(array_filter([
        !$order ? 'ออเดอร์' : null,
        $order && empty($order['frame_name']) ? 'กรอบแว่น' : null,
        $order && !orderHasLens($order) ? 'เลนส์' : null,
    ]));

    /* PD อย่างเดียวที่บังคับ — เลนส์สั่งตัดไม่ได้ถ้าไม่รู้ระยะรูม่านตา
       ส่วน FH / FRAME BOX / มุมและระยะสวมใส่ ไม่บังคับ: งานหลายแบบไม่ต้องใช้
       (เปลี่ยนเลนส์กรอบเดิม ชั้นเดียว ฯลฯ) กรอกได้ถ้ามี ไม่มีก็ปิดขั้นตอนได้ */
    $m['centering'] = array_values(array_filter([
        !$ce ? 'ค่า Center' : null,
        $ce && empty($ce['pd_total']) ? 'PD' : null,
    ]));

    /* วันนัดรับบังคับที่ขั้นนี้ — คนที่จ่ายเงินคือคนที่ถามว่า "มารับได้วันไหน"
       ถ้าปล่อยให้ข้าม เคสจะไปถึงขั้นส่งมอบโดยไม่มีวันนัดให้ใครตามงาน */
    /* "ยังไม่ชำระ" (รายการ 0 บาท ที่ยังไม่ยกเลิก) = ร้านตกลงให้ไปจ่ายตอนรับของ ยอดค้างจึงไม่กัน
       ขั้นนี้ · ยกเลิกรายการนั้นเมื่อไหร่ กลับมาต้องจ่ายครบ · เกณฑ์เดียวกับ caseStageMap() */
    $deferred = false;
    foreach ($c['payments'] ?? [] as $p) {
        if (($p['kind'] ?? '') === 'unpaid' && empty($p['cancelled_at'])) {
            $deferred = true;
        }
    }
    $m['payment'] = array_values(array_filter([
        !count($c['payments'] ?? []) ? 'การรับเงิน' : null,
        !$deferred && $balance !== null && (float) $balance > 0
            ? 'ยอดคงเหลือ ' . round2($balance) : null,
        empty($order['appointment_date']) ? 'วันนัดรับ' : null,
    ]));

    /* ยอดค้างชำระไม่ใช่เงื่อนไขของการส่งมอบ — ลูกค้ารับแว่นได้ แล้วเก็บเงินที่ขั้น
       ชำระเงินตามปกติ ที่นี่ถามอย่างเดียวว่าบันทึกการส่งมอบไว้หรือยัง */
    $m['delivery'] = $dlv && !empty($dlv['delivered_at']) ? [] : ['บันทึกการส่งมอบ'];

    return $m;
}

/**
 * Business gate — why a process cannot be *acted on* yet (as opposed to
 * merely incomplete). Only ส่งมอบ has one; the rest of the flow
 * (รับลูกค้า / วัดสายตา / ขาย / ชำระเงิน / วัด Center) is deliberately always open.
 */
function processBlocking(array $c): array
{
    $order = $c['order'] ?? null;

    return [
        'reception' => [],
        'exam'      => [],
        'sales'     => [],
        'payment'   => [],
        'centering' => [],
        'delivery'  => $order ? deliveryEvidenceMissing($c) : ['ยังไม่มีออเดอร์'],
    ];
}

/**
 * หลักฐานที่ต้องมีก่อนส่งมอบ (ร้านขอ 10 พ.ย. 2026)
 *
 *   - รูปในหัวข้อ "6. รูปภาพ / Photos" ของหน้าวัดสายตา (case_photos.kind = 'exam')
 *   - รูปในกล่อง "รูปภาพการวัด" ของหน้า PD (kind = 'centering') และ PD ขวา + ซ้าย
 *   - ใบสายตาที่ยืนยันแล้วเป็น Progressive / Bi-focal / Degressive (Test For)
 *     ต้องกรอกหน้า PD ครบทุกช่อง: FH R/L, Cor., A, B, DBL, ED, CVD, Panto
 *
 * ใช้กับเคสที่ยังไม่ส่งมอบทุกเคส รวมเคสที่เปิดก่อน 10 พ.ย. (ร้านสั่งเพิ่มวันเดียวกัน)
 * ยกเว้น: เคสเก่าจาก Access (OLD-) · งานซ่อม/ปรับแว่น · เคสที่ปิดแล้ว (is_terminal)
 * (บันทึกซ้ำหรือแก้วันส่งมอบต้องไม่ติดกฎใหม่ย้อนหลัง) · ไม่ยกเว้นด้วย delivered_at เพราะหน้าเว็บ
 * บันทึกการส่งมอบก่อนกดยืนยันขั้น — ยกเว้นตรงนั้นจะทำให้ด่านที่ /complete ไม่ทำงาน
 */
function deliveryEvidenceMissing(array $c): array
{
    if (str_starts_with((string) ($c['case_code'] ?? ''), 'OLD-')
        || trim((string) ($c['case_type'] ?? '')) === 'ซ่อม/ปรับแว่น'
        || (int) ($c['is_terminal'] ?? 0) === 1) {
        return [];
    }
    $steps = caseProcessList($c);
    $photos = [];
    foreach (Db::all("SELECT kind, COUNT(*) n FROM case_photos WHERE case_id = ? AND kind IN ('exam','centering') GROUP BY kind", (int) $c['id']) as $r) {
        $photos[$r['kind']] = (int) $r['n'];
    }
    $blank = static fn($v) => trim((string) ($v ?? '')) === '';
    $out = [];

    if (in_array('exam', $steps, true) && empty($photos['exam'])) {
        $out[] = 'รูปภาพหน้าวัดสายตา (หัวข้อ 6)';
    }
    if (!in_array('centering', $steps, true)) {
        return $out;
    }
    $ce = $c['centering'] ?? [];
    $ff = $c['frame_fitting'] ?? [];
    if (empty($photos['centering'])) {
        $out[] = 'รูปภาพการวัด (หน้า PD)';
    }
    if ($blank($ce['r_pd'] ?? null) || $blank($ce['l_pd'] ?? null)) {
        $out[] = 'PD ขวา/ซ้าย';
    }

    $testFor = '';
    foreach ($c['prescriptions'] ?? [] as $r) {
        if (($r['kind'] ?? '') === 'final' || !empty($r['confirmed_at'])) {
            $testFor = trim((string) ($r['test_for'] ?? '')) ?: $testFor;
        }
    }
    /* ชุดเดียวกับ RxSafety::MULTIFOCAL — เขียนตรงนี้เพราะไฟล์นั้นโหลดเฉพาะทาง index.php */
    if (in_array($testFor, ['Progressive', 'Bi-focal', 'Degressive'], true)) {
        $need = [
            'FH ขวา' => $ce['r_height'] ?? null, 'FH ซ้าย' => $ce['l_height'] ?? null,
            'Cor.' => $ce['corridor'] ?? null,
            'A' => $ff['frame_box_a'] ?? null, 'B' => $ff['frame_box_b'] ?? null,
            'DBL' => $ff['dbl'] ?? null, 'ED' => $ff['ed'] ?? null,
            'CVD' => $ce['vertex_distance'] ?? null, 'Panto' => $ce['pantoscopic_tilt'] ?? null,
        ];
        $gaps = array_keys(array_filter($need, $blank));
        if ($gaps) {
            $out[] = "ค่าหน้า PD ของเลนส์ $testFor: " . implode(' ', $gaps);
        }
    }
    return $out;
}

/**
 * The status a process has when nobody has pressed any of its buttons yet —
 * read off the data the case already carries, so cases created before this
 * table existed still show a truthful stepper.
 */
function processDerived(array $c, array $missing): array
{
    $order = $c['order'] ?? null;
    $out   = [];

    foreach (caseProcessList($c) as $p) {
        $done = !count($missing[$p] ?? []);
        $out[$p] = $done ? 'completed' : 'not_started';
    }

    if (count($c['prescriptions'] ?? []) && $out['exam'] !== 'completed') {
        $out['exam'] = 'in_progress';
    }
    if ($order && $out['sales'] !== 'completed') {
        $out['sales'] = 'in_progress';
    }
    if (count($c['payments'] ?? []) && $out['payment'] !== 'completed') {
        $out['payment'] = 'in_progress';
    }
    if (($c['centering'] ?? null) && $out['centering'] !== 'completed') {
        $out['centering'] = 'in_progress';
    }
    /* a case parked on a terminal status has been handed over, whatever else
       is still open — ส่งมอบ is the step that closes the case */
    if ((int) ($c['is_terminal'] ?? 0) === 1) {
        $out['delivery'] = 'completed';
    }
    return $out;
}

/** stored rows (if any) merged over the derived defaults, plus the extras the UI needs */
function caseProcessStates(array $c): array
{
    $rows = Db::all('SELECT * FROM case_processes WHERE case_id = ?', (int) $c['id']);
    $byId = [];
    foreach ($rows as $r) {
        $byId[$r['process']] = $r;
    }

    $missing  = processMissing($c);
    $blocking = processBlocking($c);
    $derived  = processDerived($c, $missing);

    $out = [];
    foreach (caseProcessList($c) as $p) {
        $row    = $byId[$p] ?? null;
        $status = $row['status'] ?? $derived[$p];
        $locked = $status === 'not_started'
            && in_array($p, GATED_PROCESSES, true)
            && count($blocking[$p]);
        $out[$p] = [
            'process'      => $p,
            'status'       => $locked ? 'locked' : $status,
            'stored'       => $row ? 1 : 0,
            'started_at'   => $row['started_at'] ?? null,
            'completed_at' => $row['completed_at'] ?? null,
            'updated_at'   => $row['updated_at'] ?? null,
            'note'         => $row['note'] ?? null,
            'missing'      => $missing[$p],
            'blocking'     => $blocking[$p],
        ];
    }
    return $out;
}

/** write one process row (create or update) */
function saveProcess(Tx $q, int $caseId, string $process, array $set): void
{
    $row = $q->get('SELECT id FROM case_processes WHERE case_id = ? AND process = ?', $caseId, $process);
    $cols = ['status', 'started_at', 'completed_at', 'note'];
    if ($row) {
        $sets = [];
        $args = [];
        foreach ($cols as $col) {
            if (array_key_exists($col, $set)) {
                $sets[] = "$col = ?";
                $args[] = $set[$col];
            }
        }
        if (!$sets) {
            return;
        }
        $args[] = (int) $row['id'];
        $q->run('UPDATE case_processes SET ' . implode(', ', $sets) . ' WHERE id = ?', ...$args);
        return;
    }
    $q->run(
        'INSERT INTO case_processes (case_id, process, status, started_at, completed_at, note)
         VALUES (?,?,?,?,?,?)',
        $caseId,
        $process,
        str_or($set['status'] ?? 'in_progress', 'in_progress'),
        $set['started_at'] ?? null,
        $set['completed_at'] ?? null,
        $set['note'] ?? null
    );
}

/** first non-terminal status of a stage group, in sort order — where a case lands */
function entryStatusOfGroup(string $group): ?string
{
    $row = Db::get(
        'SELECT code FROM case_statuses WHERE stage_group = ? AND is_terminal = 0
          ORDER BY sort_order LIMIT 1',
        $group
    );
    return $row['code'] ?? null;
}

/**
 * Completing a process nudges the case's own status forward to the first
 * process that is still open, so the board keeps telling the truth. It never
 * moves the case backwards.
 */
function advanceCaseStatus(Tx $q, array $c, array $states): void
{
    /* same reading as the board: the case is at the furthest step anything has
       happened on — not the first gap, which would drag a case back to ชำระเงิน
       the moment it takes a deposit instead of the full amount */
    $order = caseProcessList($c);
    $furthest = 0;
    foreach ($order as $idx => $p) {
        if (($states[$p]['status'] ?? 'not_started') !== 'not_started') {
            $furthest = $idx;
        }
    }
    $next = null;
    if (($states[$order[$furthest]]['status'] ?? '') !== 'completed') {
        $next = $order[$furthest];
    } else {
        for ($i = $furthest + 1; $i < count($order); $i++) {
            if (($states[$order[$i]]['status'] ?? '') !== 'completed') {
                $next = $order[$i];
                break;
            }
        }
    }
    $code = $next === null ? 'completed' : entryStatusOfGroup($next);
    if (!$code) {
        return;
    }
    $target = $q->get('SELECT sort_order FROM case_statuses WHERE code = ?', $code);
    $now    = $q->get(
        'SELECT s.sort_order FROM cases c JOIN case_statuses s ON s.code = c.status WHERE c.id = ?',
        (int) $c['id']
    );
    if ($target && $now && (int) $target['sort_order'] <= (int) $now['sort_order']) {
        return; // already at or past that point — don't drag the case back
    }
    setStatus($q, (int) $c['id'], $code, ['action' => 'process_completed']);
}

/** เริ่มทำขั้นตอนนี้ */
POST('/api/cases/:id/processes/:process/start', function (array $req) {
    $id      = int_or($req['params']['id']);
    $process = assertProcessOfCase($id, assertProcess((string) $req['params']['process']));
    caseDetail($id); // 404s if the case is gone

    Db::tx(function (Tx $q) use ($id, $process) {
        saveProcess($q, $id, $process, ['status' => 'in_progress', 'started_at' => nowStamp()]);
        logEvent($q, $id, [
            'action' => 'process_started', 'entity' => 'case_process', 'note' => $process,
        ]);
    });
    return caseDetail($id)['processes'];
});

/** ✓ ยืนยันว่าขั้นตอนนี้เสร็จแล้ว — ตรวจ requirement ก่อนเสมอ */
POST('/api/cases/:id/processes/:process/complete', function (array $req) {
    $id      = int_or($req['params']['id']);
    $process = assertProcessOfCase($id, assertProcess((string) $req['params']['process']));
    $c       = caseDetail($id);
    $missing = processMissing($c)[$process];
    if ($missing) {
        bad('ยังยืนยันขั้นตอนนี้ไม่ได้ — ขาด: ' . implode(', ', $missing));
    }
    if ($process === 'delivery' && ($gaps = processBlocking($c)['delivery'])) {
        bad('ยังส่งมอบไม่ได้ — ขาด: ' . implode(', ', $gaps));
    }
    $note = nul($req['body']['note'] ?? null);

    /* ยืนยันขั้น "ขาย" = ของออกจากคลังจริง
       ตรวจแผนก่อนแตะฐานข้อมูล เพราะ plan() อ่านอย่างเดียว ไม่ยิงเน็ต — ใบที่มี
       ช่องซึ่งหา SKU ไม่เจอ ควรถูกปฏิเสธตั้งแต่ยังไม่ได้บันทึกอะไรเลย ดีกว่าไป
       ตายกลางทางแล้วต้องถอนคืน */
    if ($process === 'sales') {
        /* ใบสั่งตัดที่เปิดแล้วแต่ลืมบันทึกออเดอร์ — ยืนยันไปใบจะค้างในคลังโดยไม่ผูกกับเคส (CASE-2026-00559) */
        if ($unsaved = rxUnsaved((int) $id)) {
            bad('มีใบสั่ง ' . implode(', ', $unsaved) . ' ที่ยังไม่ได้บันทึกเข้าออเดอร์ — ไปที่ขั้นขาย กดบันทึกออเดอร์ก่อน แล้วค่อยยืนยัน');
        }
        foreach (CaseStock::plan($c) as $line) {
            if ($line['missing']) {
                bad($line['missing']);
            }
        }
    }

    Db::tx(function (Tx $q) use ($id, $process, $note, $c) {
        saveProcess($q, $id, $process, [
            'status'       => 'completed',
            'completed_at' => nowStamp(),
            'note'         => $note,
        ]);
        $q->run(
            'UPDATE case_processes SET started_at = COALESCE(started_at, ?) WHERE case_id = ? AND process = ?',
            nowStamp(),
            $id,
            $process
        );
        logEvent($q, $id, [
            'action' => 'process_completed', 'entity' => 'case_process',
            'note'   => $process . ($note ? " — $note" : ''),
        ]);
        /* ส่งมอบเป็นขั้นสุดท้าย — ยืนยันแล้วเคสจบ ไม่มีขั้น "จบงาน" ให้กดซ้ำอีกที */
        if ($process === 'delivery') {
            setStatus($q, $id, 'completed', ['action' => 'process_completed']);
            closeOrdersOfCompletedCase($q, $id);
            return;
        }
        advanceCaseStatus($q, $c, caseDetail($id)['processes']);
    });

    /*
     * ตัดของออกจากคลังจริง — นอก transaction ข้างบนโดยตั้งใจ
     *
     * การตัดสต็อกยิงข้าม HTTP ไปที่บริการของฝั่งคลัง ทีละบรรทัด · ถือ transaction
     * ค้างไว้ข้ามการยิงเน็ตหลายรอบจะได้ lock timeout ไม่ใช่ความปลอดภัย
     *
     * ถ้าตัดไม่สำเร็จ ขั้นตอนถูกเปิดกลับเป็น "กำลังทำ" แล้วโยนสาเหตุกลับไปให้คน
     * กดเห็น · ปล่อยให้ขั้นตอนค้างเป็น "เสร็จแล้ว" ทั้งที่ของไม่ได้ออกจากคลัง คือ
     * บั๊กเดิมในรูปใหม่: ระบบบอกว่าขายแล้ว แต่จำนวนในคลังไม่ลด
     *
     * CaseStock กันตัดซ้ำเองด้วย idem_key ต่อช่องต่อสินค้า กดยืนยันซ้ำจึงไม่ตัดสองรอบ
     */
    if ($process === 'sales') {
        try {
            CaseStock::issueForCase(caseDetail($id), int_or($req['body']['employee_id'] ?? null));
        } catch (Throwable $e) {
            Db::tx(function (Tx $q) use ($id, $e) {
                saveProcess($q, $id, 'sales', ['status' => 'in_progress', 'completed_at' => null]);
                logEvent($q, $id, [
                    'action' => 'stock_issue_failed', 'entity' => 'case_process',
                    'note'   => mb_substr($e->getMessage(), 0, 250),
                ]);
            });
            throw $e;
        }
        /* Bewell: เลนส์ไม่มีสต็อก — ขายแล้วบันทึกเป็น "ใช้เลนส์" แทนการตัดของ (ใบเบิกเลนส์ของเคส)
           หลังตัดกรอบสำเร็จเท่านั้น ตัดไม่ผ่านขั้นขายถูกเปิดกลับ เลนส์ก็ต้องยังไม่นับว่าใช้ */
        Db::tx(fn(Tx $q) => LensRequisition::markUsed($q, $id, LensRequisition::actorEmployee()));
        /* Bewell: ขายแล้วส่งใบเบิกเข้า "คำขอจากสาขา" ของคลัง TimeOptic ทันที — ส่งไม่ผ่านไม่ขวางการขาย */
        Db::tx(fn(Tx $q) => TimeOpticRequests::sendForCase($q, $id, LensRequisition::actorEmployee()));
        Db::tx(fn(Tx $q) => TimeOpticRx::sendForCase($q, $id, LensRequisition::actorEmployee()));
    }

    return caseDetail($id)['processes'];
});

/** เปิดขั้นตอนที่ยืนยันไปแล้วกลับมาแก้ไข */
POST('/api/cases/:id/processes/:process/reopen', function (array $req) {
    $id      = int_or($req['params']['id']);
    $process = assertProcessOfCase($id, assertProcess((string) $req['params']['process']));
    caseDetail($id);
    $note = nul($req['body']['note'] ?? null);

    /* เปิดขั้น "ขาย" กลับมาแก้ = ของที่ตัดไปแล้วต้องกลับเข้าคลัง
       คืนก่อนเปิดขั้นตอน เพราะถ้าคืนไม่สำเร็จ ขั้นตอนต้องยังเป็น "เสร็จแล้ว" อยู่
       ให้ตรงกับของที่ยังออกไปจากคลังจริง ๆ */
    if ($process === 'sales') {
        CaseStock::returnForCase(caseDetail($id), 'เปิดขั้นการขายกลับมาแก้');
        /* Bewell: ใบเบิกที่ยังรอเบิกกลับไปเป็นร่าง — ดู LensRequisition::unmarkUsed() */
        Db::tx(function (Tx $q) use ($id) {
            TimeOpticRequests::withdrawForCase($q, $id, LensRequisition::actorEmployee());
            TimeOpticRx::withdrawForCase($q, $id, LensRequisition::actorEmployee());
            LensRequisition::unmarkUsed($q, $id, LensRequisition::actorEmployee());
        });
    }

    Db::tx(function (Tx $q) use ($id, $process, $note) {
        saveProcess($q, $id, $process, [
            'status' => 'in_progress', 'completed_at' => null, 'note' => $note,
        ]);
        logEvent($q, $id, [
            'action' => 'process_reopened', 'entity' => 'case_process',
            'note'   => $process . ($note ? " — $note" : ''),
        ]);
        /* เปิดขั้นส่งมอบกลับมา = เคสยังไม่จบ · ถอยสถานะเคสกลับมาที่ขั้นส่งมอบ และเปิด
           ออเดอร์ที่ closeOrdersOfCompletedCase() ปิดให้ (income 0) กลับด้วย ไม่งั้นเคส
           เปิดอยู่แต่ออเดอร์ปิดแล้ว · ออเดอร์ที่ปิดด้วยมือพร้อมรับเงินไม่แตะ */
        if ($process === 'delivery') {
            $open = $q->all(
                'SELECT id FROM custom_orders
                  WHERE case_id = ? AND order_closed = 1 AND COALESCE(order_close_income, 0) = 0',
                $id
            );
            foreach ($open as $o) {
                $q->run(
                    'UPDATE custom_orders SET order_closed = 0, order_close_date = NULL,
                       order_close_income = NULL WHERE id = ?',
                    (int) $o['id']
                );
                logEvent($q, $id, [
                    'action' => 'order_reopened', 'entity' => 'custom_order',
                    'entity_id' => (int) $o['id'], 'note' => 'เปิดขั้นส่งมอบกลับมาแก้',
                ]);
            }
            setStatus($q, $id, 'waiting_pickup', [
                'action' => 'process_reopened',
            ]);
        }
    });
    return caseDetail($id)['processes'];
});

/** ตั้งสถานะพิเศษ (รอ / มีปัญหา / ยังไม่เริ่ม) */
POST('/api/cases/:id/processes/:process/state', function (array $req) {
    $id      = int_or($req['params']['id']);
    $process = assertProcessOfCase($id, assertProcess((string) $req['params']['process']));
    $status  = str_or($req['body']['status'] ?? null);
    if (!in_array($status, ['not_started', 'in_progress', 'waiting', 'problem'], true)) {
        bad('สถานะไม่ถูกต้อง');
    }
    caseDetail($id);
    $note = nul($req['body']['note'] ?? null);

    Db::tx(function (Tx $q) use ($id, $process, $status, $note) {
        saveProcess($q, $id, $process, [
            'status' => $status, 'completed_at' => null, 'note' => $note,
        ]);
        logEvent($q, $id, [
            'action' => 'process_status', 'entity' => 'case_process',
            'note'   => "$process → $status" . ($note ? " — $note" : ''),
        ]);
    });
    return caseDetail($id)['processes'];
});

GET('/api/cases/:id/processes', fn(array $r) => caseDetail(int_or($r['params']['id']))['processes']);

/**
 * Where each case actually is, for a whole list at once.
 *
 * The board used to read cases.status, which is a value somebody sets by hand
 * and nothing ever checks against the work: a case could sit in "ส่งมอบ" with
 * no order and no centering. This computes the same answer the case page shows
 * — the first of the 6 processes that is not finished — for every case in one
 * pass, so the board and the case agree.
 *
 * Six aggregate queries, not one caseDetail() per row.
 */
function caseStageMap(array $caseIds): array
{
    $ids = array_values(array_unique(array_map('intval', array_filter($caseIds))));
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));

    $flat = function (array $rows, string $key = 'case_id') {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r[$key]] = $r;
        }
        return $out;
    };

    $rx = $flat(Db::all(
        "SELECT case_id,
                MAX(kind = 'final' OR confirmed_at IS NOT NULL) AS has_final,
                COUNT(*) AS n
           FROM prescriptions WHERE case_id IN ($in) GROUP BY case_id",
        ...$ids
    ));
    $filled = Sql::FILLED;
    $orders = $flat(Db::all(
        "SELECT o.case_id,
                -- เลนส์: เกณฑ์เดียวกับ orderHasLens() — ชื่อรวม หรือชื่อข้างขวา/ซ้าย (เลนส์ RX)
                -- Sql::FILLED ใช้ร่วมกับกล่อง \"ออเดอร์ว่าง\" บนหน้าแรก
                MAX($filled) AS filled,   -- ไม่ถามราคา: ราคา 0 ยืนยันขายได้ — เกณฑ์เดียวกับ processMissing()
                SUM(o.total_price - o.discount) AS net,
                MAX(o.appointment_date IS NOT NULL) AS has_appt,
                COUNT(*) AS n
           FROM custom_orders o WHERE o.case_id IN ($in) GROUP BY o.case_id",
        ...$ids
    ));
    $centering = $flat(Db::all(
        "SELECT case_id,
                -- เกณฑ์เดียวกับ processMissing(): PD เท่านั้น FH ไม่บังคับ
                MAX(pd_total IS NOT NULL AND pd_total <> '') AS done,
                COUNT(*) AS n
           FROM centerings WHERE case_id IN ($in) GROUP BY case_id",
        ...$ids
    ));
    $pay = $flat(Db::all(
        "SELECT case_id, SUM(amount) AS paid, COUNT(*) AS n, MAX(kind = 'unpaid') AS deferred,
                MAX(amount = 0 AND kind <> 'unpaid') AS free
           FROM payments WHERE case_id IN ($in) AND cancelled_at IS NULL GROUP BY case_id",
        ...$ids
    ));
    $dlv = $flat(Db::all(
        "SELECT case_id, MAX(delivered_at IS NOT NULL) AS delivered, COUNT(*) AS n
           FROM case_deliveries WHERE case_id IN ($in) GROUP BY case_id",
        ...$ids
    ));
    $stored = [];
    foreach (Db::all("SELECT case_id, process, status FROM case_processes WHERE case_id IN ($in)", ...$ids) as $r) {
        $stored[(int) $r['case_id']][$r['process']] = $r['status'];
    }
    $terminal = $flat(Db::all(
        /* case_type ติดมากับ query นี้เลย — มันอ่านตาราง cases อยู่แล้ว การเพิ่ม
           query ใหม่เพื่อถามคอลัมน์เดียวคือการยิงฐานเพิ่มฟรี ๆ ต่อการโหลดกระดานหนึ่งครั้ง */
        "SELECT c.id AS case_id, c.case_type, s.is_terminal
           FROM cases c JOIN case_statuses s ON s.code = c.status
          WHERE c.id IN ($in)",
        ...$ids
    ));

    $out = [];
    foreach ($ids as $id) {
        $paid = (float) ($pay[$id]['paid'] ?? 0);
        $net  = (float) ($orders[$id]['net'] ?? 0);
        $done = [
            'reception' => true,                                     // the case exists
            'exam'      => !empty($rx[$id]['has_final']),
            'sales'     => !empty($orders[$id]['filled']),
            'payment'   => !empty($pay[$id]['n']) && ($net > 0 || !empty($pay[$id]['free']))   // เคลมไม่คิดเงิน
                           && ($paid >= $net - 0.001 || !empty($pay[$id]['deferred']))   // "ยังไม่ชำระ"
                           && !empty($orders[$id]['has_appt']),   // เกณฑ์เดียวกับ processMissing()
            'centering' => !empty($centering[$id]['done']),
            'delivery'  => !empty($dlv[$id]['delivered']),
        ];
        /* Work that has visibly begun, whether or not it is finished. The shop
           does not queue: a customer can pay a deposit and go straight to วัด
           Center, so payment sits half-done while the job has already moved on. */
        $active = [
            'reception' => true,
            'exam'      => !empty($rx[$id]['n']),
            'sales'     => !empty($orders[$id]['n']),
            'payment'   => !empty($pay[$id]['n']),
            'centering' => !empty($centering[$id]['n']),
            'delivery'  => !empty($dlv[$id]['n']),
        ];

        /* an explicit ✓ on a process outranks what the data alone implies */
        foreach ($stored[$id] ?? [] as $process => $status) {
            if (isset($done[$process])) {
                $done[$process] = $status === 'completed';
                $active[$process] = $active[$process] || $status !== 'not_started';
            }
        }

        /* Where the job IS = the furthest step anything has happened on. If that
           step is unfinished, that is the answer; if it is finished, the answer
           is the next step still open. Reading "first unfinished step" instead
           would park a case in ชำระเงิน forever on a deposit, while the glasses
           are being cut. */
        $order = CASE_PROCESSES;
        $furthest = 0;
        foreach ($order as $idx => $p) {
            if (!empty($done[$p]) || !empty($active[$p])) {
                $furthest = $idx;
            }
        }
        $stage = 'done';
        if (empty($done[$order[$furthest]])) {
            $stage = $order[$furthest];
        } else {
            for ($i = $furthest + 1; $i < count($order); $i++) {
                if (empty($done[$order[$i]])) {
                    $stage = $order[$i];
                    break;
                }
            }
        }
        if ((int) ($terminal[$id]['is_terminal'] ?? 0) === 1) {
            $stage = 'done';
        }
        /* นับเฉพาะขั้นที่เคสใบนี้มีจริง และบอกจำนวนขั้นทั้งหมดของมันไปด้วย —
           การ์ดบนกระดานเคยหารด้วยค่าคงที่ 6 เสมอ เคสตรวจสายตาที่ทำครบแล้วจึงอ่านว่า
           "2/6 ขั้น" เหมือนงานค้าง ทั้งที่จบและปิดไปแล้ว · เคสตัดแว่นได้ครบ 6 ขั้น
           เหมือนเดิมทุกใบ ตัวเลขจึงไม่เปลี่ยนสำหรับงานหลักของร้าน */
        $list = processesFor($terminal[$id]['case_type'] ?? null);
        $out[$id] = [
            'process_stage' => $stage,
            'process_done'  => count(array_filter(array_intersect_key($done, array_flip($list)))),
            'process_total' => count($list),
        ];
    }
    return $out;
}
