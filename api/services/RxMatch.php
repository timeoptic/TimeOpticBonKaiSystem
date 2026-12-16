<?php
/**
 * Prescription Validation — เลนส์ที่เลือกในหน้าขาย ตรงกับ FINAL PRESCRIPTION ของเคสไหม
 *
 * ตัวเทียบมีที่เดียวคือที่นี่: หน้าขายถามผ่าน POST /api/orders/rx-check ตอนเลือกเลนส์
 * และ POST/PUT /api/orders ตรวจซ้ำด้วยฟังก์ชันเดียวกันก่อนบันทึก · กติกาสองฝั่งจึงไม่มี
 * ทางเพี้ยนจากกัน
 *
 * ── กติกา (ร้านตัดสิน 16 ธ.ค. 2026) ──────────────────────────────────────────
 *  - ใช้แถว prescriptions kind='final' ของเคสเท่านั้น ไม่ใช้ค่าที่วัด (measured) หรือแว่นเดิม
 *  - SPH ว่าง = ข้อมูลไม่พอ (ไม่เดาว่าเป็น 0.00)
 *  - CYL ว่าง = 0.00 — ร้านเลือกเอง ใบ Final ครึ่งหนึ่งเว้น CYL ไว้เมื่อไม่มีสายตาเอียง
 *    ผลที่ได้ยังบอกไว้ใน notes ว่า "CYL ว่าง นับเป็น 0.00" คนอ่านจะได้ไม่เข้าใจว่าพิมพ์ไว้
 *  - Reading ใช้ SPH ตามที่เขียน ไม่บวก ADD
 *  - ADD ใช้เทียบเมื่อวัตถุประสงค์เป็นเลนส์หลายระยะ (Progressive / Bi-focal / Degressive)
 *    หรือเลนส์ที่เลือกมี ADD ของตัวเอง · Final ไม่มี ADD ในกรณีนั้น = ข้อมูลไม่พอ
 *  - Transposition: แปลงทั้งสองฝั่งเป็น minus-cyl ก่อนเทียบ (+1.00 / +0.50 × 90 ≡ +1.50 / −0.50 × 180)
 *  - AXIS เทียบเฉพาะใบสั่งตัด RX ที่มีสายตาเอียง · เลนส์สต็อกไม่มีแกน (ตัดตามแกนตอนประกอบ)
 *    0 กับ 180 คือเส้นเดียวกัน
 *
 * ผลของแต่ละข้าง: match (เขียว) · mismatch (แดง) · insufficient (ส้ม — ตรวจไม่ได้)
 * สองอย่างหลังต้องมีผู้อนุมัติยืนยันพร้อมเหตุผลก่อนบันทึกการขาย
 *
 * ทดสอบที่ api/tests/102-rx-match.test.php
 */
declare(strict_types=1);

final class RxMatch
{
    /** Test For ที่เป็นเลนส์หลายระยะ — ต้องมี ADD และเลนส์ต้องมี ADD ตรงกัน */
    public const MULTIFOCAL = ['progressive', 'bi-focal', 'bifocal', 'degressive'];

    /** ชนิดเลนส์ (lens_design) ที่แปลว่าเป็นเลนส์หลายระยะ แม้ SKU จะไม่มี ADD */
    private const MULTIFOCAL_DESIGN = '/progress|bi-?focal|degress|multifocal|office|โปรเกรส|สองชั้น/i';

    private const EPS = 0.005;

    /* ── อ่านค่า ─────────────────────────────────────────────────────────── */

    /**
     * ข้อความค่าสายตา → ตัวเลข หรือ null เมื่อไม่มีค่า
     * "plano"/"pl" คือ 0 ที่มีคนเขียนไว้จริง ไม่ใช่ช่องว่าง · ลบแบบ iPad และจุลภาคอ่านได้
     */
    public static function num(mixed $v): ?float
    {
        if ($v === null || is_bool($v) || is_array($v)) {
            return null;
        }
        $s = strtolower(trim(str_replace(['−', ','], ['-', '.'], (string) $v)));
        if ($s === '') {
            return null;
        }
        if (in_array($s, ['plano', 'pl', 'pl.'], true)) {
            return 0.0;
        }
        if (!preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $s)) {
            return null;
        }
        $n = round((float) $s, 2);
        return abs($n) < self::EPS ? 0.0 : $n;
    }

    /** แกนเป็นองศาเต็ม 0–180 · นอกช่วงหรือไม่ใช่ตัวเลข = ไม่มีค่า */
    public static function axis(mixed $v): ?int
    {
        $n = self::num($v);
        if ($n === null || $n < 0 || $n > 180) {
            return null;
        }
        return (int) round($n);
    }

    /** ค่าสายตาแบบที่เขียนบนใบสั่ง: +1.25 / -0.50 / 0.00 · null คงเป็น null */
    public static function fmt(?float $n): ?string
    {
        if ($n === null) {
            return null;
        }
        if (abs($n) < self::EPS) {
            return '0.00';
        }
        return ($n > 0 ? '+' : '-') . number_format(abs($n), 2, '.', '');
    }

    public static function isMultifocalPurpose(?string $testFor): bool
    {
        return in_array(strtolower(trim((string) $testFor)), self::MULTIFOCAL, true);
    }

    /**
     * ค่าของตาข้างหนึ่งจากแถว prescriptions (ใบ Final)
     *
     * @param 'r'|'l' $eye
     * @return array{sph:?float,cyl:?float,axis:?int,add:?float,cyl_blank:bool}
     */
    public static function finalEye(array $rx, string $eye): array
    {
        $p = $eye === 'l' ? 'l_' : 'r_';
        $cylRaw = trim((string) ($rx[$p . 'cylinder'] ?? ''));
        $cyl = self::num($cylRaw);
        $add = self::num($rx[$p . 'add'] ?? null);
        return [
            'sph'       => self::num($rx[$p . 'sphere'] ?? null),
            /* ร้านเลือก: CYL ว่าง = 0.00 (ไม่มีสายตาเอียง) — ช่องที่พิมพ์อะไรแปลก ๆ ไว้ยังเป็น null */
            'cyl'       => $cylRaw === '' ? 0.0 : $cyl,
            'axis'      => self::axis($rx[$p . 'axis'] ?? null),
            /* ADD 0.00 คือไม่มีระยะใกล้ — เท่ากับไม่ได้เขียน */
            'add'       => ($add !== null && abs($add) < self::EPS) ? null : $add,
            'cyl_blank' => $cylRaw === '',
        ];
    }

    /**
     * แปลงเป็น minus-cyl — SPH' = SPH + CYL, CYL' = −CYL, AXIS' = AXIS ± 90
     *
     * @param array{sph:?float,cyl:?float,axis:?int} $e
     */
    public static function minusCyl(array $e): array
    {
        if ($e['sph'] === null || $e['cyl'] === null || $e['cyl'] <= self::EPS) {
            return $e;
        }
        $e['sph'] = round($e['sph'] + $e['cyl'], 2);
        $e['cyl'] = round(-$e['cyl'], 2);
        if ($e['axis'] !== null) {
            $a = $e['axis'] + 90;
            $e['axis'] = $a > 180 ? $a - 180 : $a;
        }
        $e['transposed'] = true;
        return $e;
    }

    /** 0 กับ 180 คือแกนเดียวกัน */
    private static function sameAxis(int $a, int $b): bool
    {
        return ($a % 180) === ($b % 180);
    }

    private static function same(?float $a, ?float $b): bool
    {
        return $a !== null && $b !== null && abs($a - $b) < self::EPS;
    }

    /* ── เทียบ ────────────────────────────────────────────────────────────── */

    /**
     * เทียบตาข้างหนึ่ง
     *
     * @param array|null $final ผลของ finalEye() — null = เคสนี้ไม่มีใบ Final
     * @param array $lens {kind:'stock'|'rx', sph, cyl, axis?, add?, design?, ref, sku?, name?}
     * @return array{status:string,rows:list<array>,notes:list<string>,final:?array,lens:array,fingerprint:string}
     */
    public static function compare(?array $final, ?string $testFor, array $lens, ?int $finalId = null): array
    {
        $notes = [];
        $insufficient = false;
        $rows = [];

        $lv = [
            'sph'  => self::num($lens['sph'] ?? null),
            'cyl'  => self::num($lens['cyl'] ?? null),
            'axis' => self::axis($lens['axis'] ?? null),
            'add'  => self::num($lens['add'] ?? null),
        ];
        if ($lv['add'] !== null && abs($lv['add']) < self::EPS) {
            $lv['add'] = null;
        }
        $isRx = ($lens['kind'] ?? '') === 'rx';

        if ($final === null) {
            return self::result('insufficient', [], ['เคสนี้ยังไม่มี Final Prescription — ตรวจความถูกต้องไม่ได้'],
                null, $lv, $lens, $testFor, $finalId);
        }

        /* สาขา: เลนส์ในรายการที่ไม่ระบุค่าสายตา = สั่งตัดตามเคส ใบเบิกส่งค่า Final ไปให้ร้านเลนส์เอง
           ค่ากำลังจึงเป็นค่า Final · ที่ยังต้องตรวจคือชนิดเลนส์ (ชั้นเดียว/หลายระยะ) กับ Test For */
        if (!empty($lens['to_final'])) {
            $design = (string) ($lens['design'] ?? '');
            $multi = $design !== '' && preg_match(self::MULTIFOCAL_DESIGN, $design);
            $lv = ['sph' => $final['sph'], 'cyl' => $final['cyl'], 'axis' => null,
                   'add' => $multi ? $final['add'] : null];
        }

        $f = self::minusCyl($final);
        $l = self::minusCyl($lv);
        if (!empty($f['transposed'])) {
            $notes[] = 'Final เขียนแบบ plus-cyl — แปลงเป็น minus-cyl ก่อนเทียบ (Transposition)';
        }
        if (!empty($l['transposed'])) {
            $notes[] = 'ค่าเลนส์เขียนแบบ plus-cyl — แปลงเป็น minus-cyl ก่อนเทียบ (Transposition)';
        }
        if (!empty($final['cyl_blank'])) {
            $notes[] = 'Final ไม่ได้กรอก CYL — นับเป็น 0.00 (ไม่มีสายตาเอียง)';
        }

        $row = function (string $field, ?string $fv, ?string $lvs, ?bool $diff) use (&$rows) {
            $rows[] = ['field' => $field, 'final' => $fv, 'lens' => $lvs, 'diff' => $diff];
        };

        /* SPH / CYL — ทุกเลนส์ */
        foreach (['sph' => 'SPH', 'cyl' => 'CYL'] as $k => $label) {
            if ($f[$k] === null) {
                $insufficient = true;
                $notes[] = "Final ไม่มีค่า $label";
                $row($k, null, self::fmt($l[$k]), null);
            } elseif ($l[$k] === null) {
                $insufficient = true;
                $notes[] = "เลนส์ที่เลือกไม่มีข้อมูล $label";
                $row($k, self::fmt($f[$k]), null, null);
            } else {
                $row($k, self::fmt($f[$k]), self::fmt($l[$k]), !self::same($f[$k], $l[$k]));
            }
        }

        /* AXIS — ใบสั่งตัดที่มีสายตาเอียงเท่านั้น */
        $hasCyl = $f['cyl'] !== null && abs($f['cyl']) >= self::EPS;
        if ($isRx && $hasCyl) {
            $fa = $f['axis'];
            $la = $l['axis'];
            if ($fa === null) {
                $insufficient = true;
                $notes[] = 'Final มีสายตาเอียงแต่ไม่มี AXIS';
                $row('axis', null, $la === null ? null : (string) $la, null);
            } elseif ($la === null) {
                $insufficient = true;
                $notes[] = 'ใบสั่งตัดไม่มี AXIS';
                $row('axis', (string) $fa, null, null);
            } else {
                $row('axis', (string) $fa, (string) $la, !self::sameAxis($fa, $la));
            }
        } elseif ($isRx) {
            $row('axis', $f['axis'] === null ? null : (string) $f['axis'], $l['axis'] === null ? null : (string) $l['axis'], false);
        }

        /* ADD — ตามวัตถุประสงค์และชนิดเลนส์ */
        $design = (string) ($lens['design'] ?? '');
        $lensIsMulti = $l['add'] !== null || ($design !== '' && preg_match(self::MULTIFOCAL_DESIGN, $design));
        $purposeMulti = self::isMultifocalPurpose($testFor);
        if ($purposeMulti || $lensIsMulti) {
            if ($f['add'] === null) {
                $insufficient = true;
                $notes[] = $purposeMulti
                    ? "Final ใช้สำหรับ $testFor แต่ไม่มีค่า ADD"
                    : 'เลนส์ที่เลือกเป็นเลนส์หลายระยะ แต่ Final ไม่มีค่า ADD';
                $row('add', null, self::fmt($l['add']), null);
            } elseif ($l['add'] === null) {
                if ($lensIsMulti) {
                    $insufficient = true;
                    $notes[] = 'เลนส์หลายระยะที่เลือกไม่มีข้อมูล ADD';
                    $row('add', self::fmt($f['add']), null, null);
                } else {
                    /* Final ต้องการเลนส์หลายระยะ แต่เลือกเลนส์ชั้นเดียว — ไม่ใช่ข้อมูลขาด เป็นค่าต่างจริง */
                    $notes[] = "Final ใช้สำหรับ $testFor (ADD " . self::fmt($f['add']) . ') แต่เลนส์ที่เลือกไม่มี ADD';
                    $row('add', self::fmt($f['add']), null, true);
                }
            } else {
                $row('add', self::fmt($f['add']), self::fmt($l['add']), !self::same($f['add'], $l['add']));
            }
        } elseif ($f['add'] !== null) {
            /* เลนส์ชั้นเดียวสำหรับ Distance / Reading / Computer — ADD ไม่ได้อยู่ในเลนส์ บอกไว้ให้เห็น */
            $row('add', self::fmt($f['add']), null, false);
            $notes[] = 'Final มี ADD แต่ใช้สำหรับ ' . ($testFor ?: 'ไม่ระบุ') . ' — เลนส์ชั้นเดียวไม่เทียบ ADD';
        }

        $anyDiff = (bool) array_filter($rows, fn($r) => $r['diff'] === true);
        $status = $anyDiff ? 'mismatch' : ($insufficient ? 'insufficient' : 'match');
        return self::result($status, $rows, $notes, $f, $l, $lens, $testFor, $finalId);
    }

    private static function result(
        string $status, array $rows, array $notes, ?array $f, array $l, array $lens, ?string $testFor, ?int $finalId
    ): array {
        $vals = fn(?array $e) => $e === null ? null : [
            'sph'  => self::fmt($e['sph'] ?? null),
            'cyl'  => self::fmt($e['cyl'] ?? null),
            'axis' => isset($e['axis']) && $e['axis'] !== null ? (string) $e['axis'] : null,
            'add'  => self::fmt($e['add'] ?? null),
        ];
        $finalVals = $vals($f);
        $lensVals  = $vals($l);
        /* ลายนิ้วมือของสิ่งที่ถูกยืนยัน — Final (ใบไหน ค่าอะไร ใช้ทำอะไร) กับเลนส์ (ชิ้นไหน ค่าอะไร)
           เปลี่ยนเลนส์หรือแก้ Final หลังยืนยันแล้ว ลายนิ้วมือเปลี่ยน การยืนยันเดิมจึงใช้ไม่ได้เอง */
        $fingerprint = sha1(json_encode([
            $finalId, $testFor, $finalVals,
            $lens['kind'] ?? null, isset($lens['ref']) ? (int) $lens['ref'] : null, $lensVals,
        ]));
        return [
            'status'      => $status,
            'rows'        => $rows,
            'notes'       => $notes,
            'final'       => $finalVals,
            'lens'        => $lensVals + [
                'kind' => $lens['kind'] ?? null,
                'ref'  => isset($lens['ref']) ? (int) $lens['ref'] : null,
                'sku'  => $lens['sku'] ?? null,
                'name' => $lens['name'] ?? null,
            ],
            'fingerprint' => $fingerprint,
        ];
    }

    /* ── ข้อมูลจากฐาน ────────────────────────────────────────────────────── */

    /** ใบ Final ล่าสุดของเคส — ไม่มีคืน null (ไม่ถอยไปใช้ measured) */
    public static function finalOf(int $caseId): ?array
    {
        return Db::get(
            "SELECT * FROM prescriptions WHERE case_id = ? AND kind = 'final' ORDER BY id DESC LIMIT 1",
            $caseId
        ) ?: null;
    }

    /**
     * ค่าของเลนส์ในช่องหนึ่ง จากฐาน — ไม่เชื่อค่าที่หน้าเว็บส่งมา
     *
     * @param array{kind:string,ref:int} $slot
     */
    public static function lensOf(array $slot): ?array
    {
        $ref = (int) ($slot['ref'] ?? 0);
        if (!$ref) {
            return null;
        }
        if (($slot['kind'] ?? '') === 'catalog') {
            $c = Db::get('SELECT code, lens_name, lens_type, sph, cyl, add_power FROM lens_catalog WHERE id = ?', $ref);
            if (!$c) {
                return ['kind' => 'catalog', 'ref' => $ref, 'missing' => true];
            }
            $blank = fn($v) => trim((string) $v) === '';
            return [
                'kind' => 'catalog', 'ref' => $ref,
                'sph' => $c['sph'], 'cyl' => $c['cyl'], 'axis' => null, 'add' => $c['add_power'],
                'to_final' => $blank($c['sph']) && $blank($c['cyl']),
                'design' => (string) $c['lens_type'],
                'sku' => $c['code'], 'name' => $c['lens_name'],
            ];
        }
        if (($slot['kind'] ?? '') === 'rx') {
            $r = Db::get(
                'SELECT r.sph, r.cyl, r.axis, r.add_power, p.sku, p.name AS product_name, p.attributes
                   FROM rx_orders r
                   JOIN inventory_logs g ON g.id = r.log_id
                   LEFT JOIN products p   ON p.id = g.product_id
                  WHERE r.log_id = ?',
                $ref
            );
            if (!$r) {
                return ['kind' => 'rx', 'ref' => $ref, 'missing' => true];
            }
            $attrs = json_decode((string) ($r['attributes'] ?? ''), true) ?: [];
            return [
                'kind' => 'rx', 'ref' => $ref,
                'sph' => $r['sph'], 'cyl' => $r['cyl'], 'axis' => $r['axis'], 'add' => $r['add_power'],
                'design' => (string) ($attrs['lens_design'] ?? ''),
                'sku' => $r['sku'], 'name' => $r['product_name'],
            ];
        }
        $lot = Db::get('SELECT product_id, sku, product_name, lens_design, source FROM v_stock_lot_all WHERE id = ?', $ref);
        if (!$lot) {
            return ['kind' => 'stock', 'ref' => $ref, 'missing' => true];
        }
        /* ของเก่าจากระบบเดิม (legacy_stock) ไม่มีแถวใน products — ไม่มีค่าสายตาให้เทียบ */
        $p = $lot['product_id'] && ($lot['source'] ?? '') !== 'legacy'
            ? Db::get('SELECT attributes FROM products WHERE id = ?', (int) $lot['product_id'])
            : null;
        $attrs = json_decode((string) ($p['attributes'] ?? ''), true) ?: [];
        return [
            'kind' => 'stock', 'ref' => $ref,
            'sph' => $attrs['sph'] ?? null, 'cyl' => $attrs['cyl'] ?? null,
            'axis' => null, 'add' => $attrs['add'] ?? null,
            'design' => (string) ($attrs['lens_design'] ?? $lot['lens_design'] ?? ''),
            'sku' => $lot['sku'], 'name' => $lot['product_name'],
        ];
    }

    /**
     * ช่องเลนส์ R/L ของออเดอร์ (ตามที่หน้าขายแสดง): R = lens_product_id / lens_r_rx_id,
     * L = right_lens_product_id / lens_l_rx_id · เลนส์สต็อกชนะใบสั่งตัดเหมือนหน้าขาย
     *
     * @return array{r:?array{kind:string,ref:int}, l:?array{kind:string,ref:int}}
     */
    public static function slotsOf(array $o): array
    {
        /* สาขา: เลนส์จากรายการเลนส์ (lens_catalog) ไม่มีล็อตและไม่มีใบสั่งตัด — เหลือแค่รหัสใน lens_{r,l}_sku */
        $slot = function (?int $stock, ?int $rx, mixed $sku): ?array {
            if ($stock) {
                return ['kind' => 'stock', 'ref' => $stock];
            }
            if ($rx) {
                return ['kind' => 'rx', 'ref' => $rx];
            }
            $sku = trim((string) $sku);
            if ($sku === '') {
                return null;
            }
            $c = Db::get('SELECT id FROM lens_catalog WHERE code = ?', $sku);
            return $c ? ['kind' => 'catalog', 'ref' => (int) $c['id']] : null;
        };
        return [
            'r' => $slot(int_or($o['lens_product_id'] ?? null), int_or($o['lens_r_rx_id'] ?? null), $o['lens_r_sku'] ?? null),
            'l' => $slot(int_or($o['right_lens_product_id'] ?? null), int_or($o['lens_l_rx_id'] ?? null), $o['lens_l_sku'] ?? null),
        ];
    }

    /**
     * ตรวจทั้งออเดอร์ — ไม่มีเคส = ไม่มี Final ให้อ้างอิง ไม่ตรวจ (คืน null)
     *
     * @param array{r:?array,l:?array} $slots
     */
    public static function check(?int $caseId, array $slots): ?array
    {
        if (!$caseId) {
            return null;
        }
        $rx = self::finalOf($caseId);
        $testFor = $rx ? (str_or($rx['test_for'] ?? null) ?: null) : null;
        $out = [
            'case_id' => $caseId,
            'final'   => $rx ? [
                'id'        => (int) $rx['id'],
                'test_for'  => $testFor,
                'test_date' => $rx['test_date'] ?? null,
                'r'         => self::finalView($rx, 'r'),
                'l'         => self::finalView($rx, 'l'),
            ] : null,
            'sides'   => ['r' => null, 'l' => null],
        ];
        foreach (['r', 'l'] as $side) {
            $slot = $slots[$side] ?? null;
            if (!$slot) {
                continue;
            }
            $lens = self::lensOf($slot);
            if (!$lens || !empty($lens['missing'])) {
                $out['sides'][$side] = self::result('insufficient', [], ['ไม่พบข้อมูลเลนส์ชิ้นนี้ในคลัง'],
                    null, ['sph' => null, 'cyl' => null, 'axis' => null, 'add' => null],
                    $slot, $testFor, $rx ? (int) $rx['id'] : null) + ['side' => $side];
                continue;
            }
            $out['sides'][$side] = self::compare(
                $rx ? self::finalEye($rx, $side) : null, $testFor, $lens, $rx ? (int) $rx['id'] : null
            ) + ['side' => $side];
        }
        return $out;
    }

    /**
     * ค่าอ้างอิงที่หน้าขายโชว์เหนือช่องค้นหา + ค่าตั้งต้นของช่องค้นหา SPH / CYL / ADD
     * ค่าค้นหาเป็น minus-cyl (แบบเดียวกับ SKU ในคลัง) · ADD เติมเฉพาะเลนส์หลายระยะ
     * เพราะเลนส์ชั้นเดียวในคลังไม่มี ADD ใส่ไปแล้วจะค้นไม่เจออะไรเลย
     */
    private static function finalView(array $rx, string $eye): array
    {
        $e = self::finalEye($rx, $eye);
        $m = self::minusCyl($e);
        $multi = self::isMultifocalPurpose($rx['test_for'] ?? null);
        return [
            'sph'       => self::fmt($e['sph']),
            'cyl'       => $e['cyl_blank'] ? null : self::fmt($e['cyl']),
            'axis'      => $e['axis'] === null ? null : (string) $e['axis'],
            'add'       => self::fmt($e['add']),
            'search'    => [
                'sph' => self::fmt($m['sph']) ?? '',
                'cyl' => self::fmt($m['cyl']) ?? '',
                'add' => $multi ? (self::fmt($e['add']) ?? '') : '',
            ],
            /* ค่าตั้งต้นของใบสั่งตัด RX — ค่าตามใบ Final (minus-cyl) ช่องที่ไม่มีค่าเว้นว่าง */
            'rx'        => [
                'sph'  => self::fmt($m['sph']) ?? '',
                'cyl'  => self::fmt($m['cyl']) ?? '',
                'axis' => $m['axis'] === null ? '' : (string) $m['axis'],
                'add'  => self::fmt($e['add']) ?? '',
            ],
        ];
    }

    /* ── บันทึก / ด่านก่อนบันทึก ─────────────────────────────────────────── */

    /** แถวยืนยันที่ยังใช้อยู่ของออเดอร์ (ข้างละแถว) — ตารางยังไม่ถูกสร้างก็คืนว่าง */
    public static function activeFor(int $orderId): array
    {
        try {
            $rows = Db::all(
                'SELECT * FROM rx_validations WHERE order_id = ? AND superseded_at IS NULL ORDER BY id',
                $orderId
            );
        } catch (Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            foreach (['final_values', 'lens_values', 'diffs'] as $k) {
                $r[$k] = json_decode((string) ($r[$k] ?? ''), true);
            }
            $out[$r['side']] = $r;
        }
        return $out;
    }

    /**
     * ด่านก่อนบันทึก — ข้างที่ไม่ตรง/ตรวจไม่ได้ ต้องมีการยืนยันที่ลายนิ้วมือตรงกับตอนนี้
     *
     * ข้างที่ "ไม่ได้เปลี่ยน" จากออเดอร์ที่บันทึกไว้:
     *  - มีแถวยืนยันลายนิ้วมือเดียวกัน → ผ่าน
     *  - มีแถวแต่ลายนิ้วมือไม่ตรง (แก้ Final หลังยืนยัน) → ต้องยืนยันใหม่
     *  - ไม่มีแถวเลย (ออเดอร์ก่อนมีระบบนี้) → ผ่าน ไม่ย้อนบังคับของเก่า
     *
     * @param array|null $check ผลของ check()
     * @param array<string,mixed> $confirm body['rx_confirm']
     * @param array{r:?array,l:?array}|null $before ช่องของออเดอร์ที่บันทึกไว้ (null = ออเดอร์ใหม่)
     * @return array<string,array> การยืนยันที่ผ่านด่าน แยกตามข้าง
     */
    public static function gate(?array $check, mixed $confirm, ?array $before, array $active): array
    {
        if ($check === null) {
            return [];
        }
        $confirm = is_array($confirm) ? $confirm : [];
        $accepted = [];
        $failing = [];
        foreach (['r', 'l'] as $side) {
            $res = $check['sides'][$side] ?? null;
            if (!$res || $res['status'] === 'match') {
                continue;
            }
            $c = is_array($confirm[$side] ?? null) ? $confirm[$side] : null;
            if ($c && ($c['fingerprint'] ?? null) === $res['fingerprint']) {
                $reason = trim((string) ($c['reason'] ?? ''));
                $approver = int_or($c['approver_employee_id'] ?? null);
                if ($reason === '') {
                    bad('กรุณาระบุเหตุผลที่ใช้ค่าสายตาต่างจาก Final (' . strtoupper($side) . ')');
                }
                $emp = $approver ? Db::get('SELECT id, employee_name FROM employees WHERE id = ?', $approver) : null;
                if (!$emp) {
                    bad('กรุณาเลือกผู้อนุมัติที่มีอยู่ในรายชื่อพนักงาน (' . strtoupper($side) . ')');
                }
                $accepted[$side] = [
                    'reason' => mb_substr($reason, 0, 500),
                    'approver_employee_id' => (int) $emp['id'],
                    'approver_name' => $emp['employee_name'],
                ];
                continue;
            }
            $same = $before !== null && self::sameSlot($before[$side] ?? null, self::slotOfResult($res));
            if ($same) {
                $row = $active[$side] ?? null;
                if ($row === null) {
                    continue; // ออเดอร์ก่อนมีระบบนี้
                }
                if (($row['fingerprint'] ?? null) === $res['fingerprint'] && $row['status'] !== 'match') {
                    continue; // ยืนยันไว้แล้ว ไม่มีอะไรเปลี่ยน
                }
            }
            $failing[] = $side;
        }
        if ($failing) {
            throw new HttpError(409, 'ค่าสายตาไม่ตรงกับ Final Prescription ('
                . implode(', ', array_map('strtoupper', $failing))
                . ') — ต้องระบุเหตุผลและผู้อนุมัติก่อนบันทึก', [
                    'reason'   => 'rx_unconfirmed',
                    'sides'    => $failing,
                    'rx_check' => $check,
                ]);
        }
        return $accepted;
    }

    private static function slotOfResult(array $res): ?array
    {
        return isset($res['lens']['kind'], $res['lens']['ref'])
            ? ['kind' => $res['lens']['kind'], 'ref' => (int) $res['lens']['ref']]
            : null;
    }

    private static function sameSlot(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        return $a['kind'] === $b['kind'] && (int) $a['ref'] === (int) $b['ref'];
    }

    /**
     * Audit Log — เก็บค่าอ้างอิง Final ณ เวลาขาย ทุกข้างที่มีเลนส์ (ตรงหรือไม่ตรง)
     *
     * เขียนแถวใหม่เฉพาะเมื่อมีอะไรเปลี่ยน (ลายนิ้วมือต่างจากแถวที่ใช้อยู่ หรือมีการยืนยันใหม่)
     * แถวเก่าถูกปิด (superseded_at) ไม่ถูกลบ · ข้างที่ล้างเลนส์ออก แถวที่ใช้อยู่ถูกปิด
     * ไม่แตะใบ Final ในทุกกรณี
     */
    public static function record(Tx $q, int $orderId, ?array $check, array $accepted, ?int $sellerId): void
    {
        if ($check === null) {
            return;
        }
        $o = $q->get(
            'SELECT o.invoice_code, o.case_id, c.case_code
               FROM custom_orders o LEFT JOIN cases c ON c.id = o.case_id WHERE o.id = ?',
            $orderId
        );
        $actor = class_exists('StockModule') ? StockModule::actor() : null;
        foreach (['r', 'l'] as $side) {
            $res = $check['sides'][$side] ?? null;
            $cur = $q->get(
                'SELECT id, fingerprint, status FROM rx_validations
                  WHERE order_id = ? AND side = ? AND superseded_at IS NULL ORDER BY id DESC LIMIT 1',
                $orderId,
                $side
            );
            if (!$res) {
                if ($cur) {
                    $q->run('UPDATE rx_validations SET superseded_at = NOW() WHERE id = ?', (int) $cur['id']);
                }
                continue;
            }
            $acc = $accepted[$side] ?? null;
            if ($cur && $cur['fingerprint'] === $res['fingerprint'] && !$acc) {
                continue;
            }
            if ($cur) {
                $q->run('UPDATE rx_validations SET superseded_at = NOW() WHERE id = ?', (int) $cur['id']);
            }
            $diffs = array_values(array_filter($res['rows'], fn($r) => $r['diff'] === true));
            $q->run(
                'INSERT INTO rx_validations
                   (order_id, invoice_code, case_id, case_code, side, lens_kind, lens_ref, lens_sku, lens_name,
                    final_prescription_id, test_for, final_values, lens_values, diffs, notes, status, fingerprint,
                    reason, approver_employee_id, approver_name, actor_user_id, actor_name, seller_employee_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                $orderId,
                $o['invoice_code'] ?? null,
                int_or($o['case_id'] ?? null),
                $o['case_code'] ?? null,
                $side,
                $res['lens']['kind'],
                $res['lens']['ref'],
                $res['lens']['sku'],
                $res['lens']['name'] !== null ? mb_substr((string) $res['lens']['name'], 0, 190) : null,
                $check['final']['id'] ?? null,
                $check['final']['test_for'] ?? null,
                json_encode($res['final'], JSON_UNESCAPED_UNICODE),
                json_encode($res['lens'], JSON_UNESCAPED_UNICODE),
                json_encode($diffs, JSON_UNESCAPED_UNICODE),
                $res['notes'] ? mb_substr(implode(' · ', $res['notes']), 0, 500) : null,
                $res['status'],
                $res['fingerprint'],
                $acc['reason'] ?? null,
                $acc['approver_employee_id'] ?? null,
                $acc['approver_name'] ?? null,
                isset($actor['id']) ? (int) $actor['id'] : null,
                $actor['displayName'] ?? ($actor['username'] ?? null),
                $sellerId
            );
            if ($acc) {
                logEvent($q, int_or($o['case_id'] ?? null), [
                    'action'      => 'rx_override',
                    'entity'      => 'custom_order',
                    'entity_id'   => $orderId,
                    'employee_id' => $acc['approver_employee_id'],
                    'note'        => mb_substr(strtoupper($side) . ' ใช้ค่าต่างจาก Final: ' . $acc['reason']
                        . ' · อนุมัติ ' . $acc['approver_name'], 0, 250),
                ]);
            }
        }
    }
}
