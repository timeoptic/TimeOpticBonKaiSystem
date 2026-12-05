<?php

declare(strict_types=1);

/**
 * ดึงรายชื่อเลนส์จากคลัง TimeOptic (ระบบหลัก) มาใส่ lens_catalog ของ Bewell (ร้านขอ 30 พ.ย. 2026)
 *
 * เดิม lens_catalog คือรายชื่อจำลอง 1,582 รายการจากไฟล์ Excel เก่า (deploy/bewell-lens-catalog-mock.sql)
 * ชื่อสั้นกว่าของจริง ("G Auto (1.50) …" แทน "G Auto Single Vision (1.50) …") และขาดอีกหลายพันรุ่น
 * รหัส LNS-xxxx ตรงกับ SKU ของระบบหลักอยู่แล้ว จึงจับคู่ด้วยรหัส
 *
 * กติกา:
 *   · รหัสที่ยังไม่มี → เพิ่ม (ราคาขาย 0 · ระบบหลักไม่มีราคาขายเลนส์) เปิดใช้งาน
 *   · รหัสที่มีแล้ว   → แก้ชื่อ ยี่ห้อ ชนิด Index Coating SPH CYL ADD ให้ตรงระบบหลัก
 *                       **ไม่แตะ** ราคาขาย ต้นทุน สถานะเปิด/ปิด และลำดับ — ของร้านเอง
 *   · รหัสที่ระบบหลักไม่มี → ปล่อยไว้ตามเดิม ไม่ลบ ไม่ปิด
 *
 * ดึงผ่าน stock-api ด้วยบัญชีเชื่อมคลังตัวเดียวกับใบเบิก (TimeOpticRequests) — อ่านอย่างเดียว
 */
final class LensCatalogSync
{
    /** ช่องที่ระบบหลักเป็นเจ้าของ — เทียบ/เขียนเฉพาะช่องเหล่านี้ */
    public const FIELDS = ['lens_name', 'lens_type', 'lens_index', 'coating', 'brand', 'sph', 'cyl', 'add_power'];

    /**
     * แถวสินค้าจาก stock-api (/products) → ค่าของ lens_catalog · null = แถวใช้ไม่ได้
     *
     * @param array<string,mixed> $p
     * @return array<string,string|null>|null
     */
    public static function map(array $p): ?array
    {
        $code = strtoupper(trim((string) ($p['sku'] ?? '')));
        $name = trim((string) ($p['name'] ?? ''));
        if ($code === '' || $name === '' || !preg_match('/^[A-Z0-9][A-Z0-9._-]*$/', $code)) {
            return null;
        }
        /* RX-xxxx = สินค้าเลนส์สั่งตัดของระบบหลัก ไม่ใช่เลนส์สต็อก และรหัสชนกับสินค้า RX ของ Bewell เอง
           (RX-0007 ระบบหลัก = Zeiss, Bewell = Essilor) — ไม่เอาเข้ารายการ (30 พ.ย. 2026) */
        if (str_starts_with($code, 'RX-')) {
            return null;
        }
        $text = static function (mixed $v, int $max): ?string {
            $v = trim((string) ($v ?? ''));
            return $v === '' ? null : mb_substr($v, 0, $max);
        };
        return [
            'code'       => mb_substr($code, 0, 40),
            'lens_name'  => mb_substr($name, 0, 160),
            'lens_type'  => $text($p['lensDesign'] ?? null, 60) ?? 'Lens',
            'lens_index' => $text($p['lensIndex'] ?? null, 10),
            'coating'    => $text($p['coating'] ?? null, 80),
            'brand'      => $text($p['brand'] ?? null, 80),
            'sph'        => self::power($p['sph'] ?? null, false),
            'cyl'        => self::power($p['cyl'] ?? null, false),
            'add_power'  => self::power($p['add'] ?? null, true),
        ];
    }

    /** ค่าสายตาให้อยู่รูปเดียวกับรายชื่อเดิม: "-1.00" · "0.50" · "0.00" · ADD มีเครื่องหมาย "+2.75" */
    public static function power(mixed $v, bool $signed): ?string
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return null;
        }
        $n = (float) $v;
        if (abs($n) < 0.005) {
            $n = 0.0;
        }
        return ($signed && $n > 0 ? '+' : '') . number_format($n, 2, '.', '');
    }

    /**
     * เทียบรายการจากระบบหลักกับของในฐาน — ไม่แตะฐาน
     *
     * @param list<array<string,mixed>> $remote แถวจาก stock-api
     * @param array<string,array<string,mixed>> $local code => แถว lens_catalog
     * @return array{add:list<array>,update:list<array>,same:int,skipped:int,fetched:int}
     */
    public static function plan(array $remote, array $local): array
    {
        $add = [];
        $update = [];
        $same = 0;
        $skipped = 0;
        $seen = [];
        foreach ($remote as $p) {
            $v = self::map($p);
            if ($v === null || isset($seen[$v['code']])) {
                $skipped++;
                continue;
            }
            $seen[$v['code']] = true;
            $old = $local[$v['code']] ?? null;
            if ($old === null) {
                $add[] = $v;
                continue;
            }
            $changed = false;
            foreach (self::FIELDS as $f) {
                if (self::norm($old[$f] ?? null) !== self::norm($v[$f])) {
                    $changed = true;
                    break;
                }
            }
            if ($changed) {
                $update[] = ['id' => (int) $old['id'], 'old_name' => (string) $old['lens_name']] + $v;
            } else {
                $same++;
            }
        }
        return ['add' => $add, 'update' => $update, 'same' => $same, 'skipped' => $skipped, 'fetched' => count($remote)];
    }

    private static function norm(mixed $v): string
    {
        return trim((string) ($v ?? ''));
    }

    /**
     * ดึงจากระบบหลักแล้วเขียนลงฐาน (transaction เดียว)
     *
     * @param bool $renumber เรียงลำดับ (sort_order) ใหม่ทั้งตารางตามชื่อ — ใช้ครั้งแรกตอนเปลี่ยนจาก
     *                       รายชื่อจำลอง ปุ่มในหน้าเว็บไม่ใช้ (ลำดับที่แอดมินตั้งไว้ต้องอยู่)
     * @return array{fetched:int,added:int,updated:int,same:int,skipped:int,sample:list<string>}
     */
    public static function run(?int $employee, bool $apply = true, bool $renumber = false, ?array $remote = null): array
    {
        $remote ??= TimeOpticRequests::lensProducts();
        if (!$remote) {
            throw new HttpError(502, 'คลัง TimeOptic ไม่ส่งรายการเลนส์กลับมา — ไม่ได้แก้อะไร', ['reason' => 'timeoptic_empty']);
        }

        return Db::tx(function (Tx $q) use ($remote, $employee, $apply, $renumber): array {
            $local = [];
            foreach ($q->all('SELECT * FROM lens_catalog FOR UPDATE') as $r) {
                $local[strtoupper((string) $r['code'])] = $r;
            }
            $plan = self::plan($remote, $local);

            $out = [
                'fetched' => $plan['fetched'],
                'added'   => count($plan['add']),
                'updated' => count($plan['update']),
                'same'    => $plan['same'],
                'skipped' => $plan['skipped'],
                'sample'  => array_map(
                    static fn(array $u) => "{$u['code']}: {$u['old_name']} → {$u['lens_name']}",
                    array_slice($plan['update'], 0, 5)
                ),
            ];
            if (!$apply) {
                return $out;
            }

            /* ตัวใหม่ต่อท้ายลำดับเดิม เรียงตามชื่อกันเอง — ไม่ไปแทรกลำดับที่แอดมินตั้งไว้ */
            $next = (int) ($q->all('SELECT COALESCE(MAX(sort_order), 0) AS m FROM lens_catalog')[0]['m'] ?? 0);
            $adds = $plan['add'];
            usort($adds, static fn(array $a, array $b) => strnatcasecmp($a['lens_name'], $b['lens_name']));
            foreach ($adds as $v) {
                $next += 10;
                $q->run(
                    'INSERT INTO lens_catalog (code, lens_name, lens_type, lens_index, coating, brand, sph, cyl, add_power,
                       selling_price, active, sort_order, created_by, updated_by)
                     VALUES (?,?,?,?,?,?,?,?,?,0,1,?,?,?)',
                    $v['code'], $v['lens_name'], $v['lens_type'], $v['lens_index'], $v['coating'], $v['brand'],
                    $v['sph'], $v['cyl'], $v['add_power'], $next, $employee, $employee
                );
            }
            foreach ($plan['update'] as $v) {
                $q->run(
                    'UPDATE lens_catalog SET lens_name = ?, lens_type = ?, lens_index = ?, coating = ?, brand = ?,
                       sph = ?, cyl = ?, add_power = ?, updated_by = ? WHERE id = ?',
                    $v['lens_name'], $v['lens_type'], $v['lens_index'], $v['coating'], $v['brand'],
                    $v['sph'], $v['cyl'], $v['add_power'], $employee, $v['id']
                );
            }

            if ($renumber) {
                $rows = $q->all('SELECT id, lens_name FROM lens_catalog');
                usort($rows, static fn(array $a, array $b) => strnatcasecmp($a['lens_name'], $b['lens_name']));
                foreach ($rows as $i => $r) {
                    $q->run('UPDATE lens_catalog SET sort_order = ? WHERE id = ?', ($i + 1) * 10, (int) $r['id']);
                }
            }
            return $out;
        });
    }
}
