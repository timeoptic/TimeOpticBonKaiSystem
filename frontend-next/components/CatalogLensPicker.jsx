'use client';
/**
 * เลือกเลนส์จากรายการเลนส์ของ Bewell (lens_catalog) — หน้าตาเดียวกับการเลือกเลนส์จากคลัง
 * (LensPicker ตัวเดิม: ช่องค้นหา Coating SPH/CYL และรายการชื่อเลนส์) ต่างกันแค่แหล่งข้อมูล
 *
 * SPH/CYL กรองตรงค่าแบบคลัง (รุ่นที่ไม่ระบุค่าสายตาใช้ได้ทุกค่า) · แถวที่ส่งออกไปมี id เป็น null เสมอ
 * ขั้นขายจึงไม่ตัดสต็อกเลนส์ของสาขา
 *
 * ช่องคงเหลือ = ยอดในคลัง TimeOptic (ระบบหลัก) ตามรหัส LNS- ข้อความเดียวกับหน้าขายของระบบหลัก
 * ("เหลือ N ชิ้น · 2 ล็อต" / "หมดสต็อก" / "ยังไม่เคยรับของเข้า") — ร้านขอ 5 ธ.ค. 2026
 * ยอดมาจาก GET /api/lens-catalog/stock (แคชฝั่งเซิร์ฟเวอร์ 60 วินาที) ดึงไม่ได้ก็ยังเลือกเลนส์ได้ตามเดิม
 * props ชุดเดียวกับ StockPicker เพื่อสลับแทนกันได้ใน OrderFormView
 */
import { useState } from 'react';
import { api } from '../lib/apiClient.js';
import { LensPicker } from './LensPicker.jsx';
import { Icon } from './Icon.jsx';
import { searchCatalog, toStockRow } from '../lib/lens/lensSource.js';

/* ขอรายการครั้งเดียวต่อหน้า — สองข้าง (R/L) ใช้ชุดเดียวกัน */
let cache = null;
function loadCatalog() {
  if (!cache) {
    cache = api.get('/api/lens-catalog', { active: 1 }).catch((e) => {
      cache = null;
      throw e;
    });
  }
  return cache;
}

/* ยอดคงเหลือจากคลัง TimeOptic — เก็บไว้ 60 วินาที เปิดตัวเลือกใหม่หลังจากนั้นได้ยอดล่าสุด
   ดึงไม่ได้ → แผนที่ว่าง (ช่องคงเหลือขึ้นว่าดูยอดไม่ได้) ไม่ทำให้การเลือกเลนส์พัง */
let stockCache = null;
let stockAt = 0;
function loadStock() {
  if (!stockCache || Date.now() - stockAt > 60000) {
    stockAt = Date.now();
    stockCache = api.get('/api/lens-catalog/stock').then((res) => res?.rows || {}).catch(() => {
      stockAt = 0;
      return null;
    });
  }
  return stockCache;
}

/* rows ของ GET /api/lens-catalog/stock: { "LNS-0019": [คงเหลือ, ล็อตที่มีของ, เคยรับเข้า 1/0] } */
const withStock = (row, map) => {
  if (!map) return { ...row, central: undefined };
  const v = map[String(row.sku || '').toUpperCase()];
  return { ...row, central: v ? { left: v[0], lots: v[1], received: !!v[2] } : null };
};

/* ข้อความเดียวกับ lensStock ใน StockPicker ของระบบหลัก
   central: undefined = ดึงยอดไม่ได้ · null = ระบบหลักไม่มีรหัสนี้ */
const lensStock = (r) => {
  const c = r.central;
  if (c === undefined) return { text: 'ดูยอดคลังไม่ได้', tone: 'new' };
  if (c === null) return { text: 'ไม่มีในคลัง TimeOptic', tone: 'new' };
  if (!c.received) return { text: 'ยังไม่เคยรับของเข้า', tone: 'new' };
  const text = [
    c.left ? `เหลือ ${c.left} ชิ้น` : 'หมดสต็อก',
    c.lots > 1 ? `${c.lots} ล็อต` : null,
  ].filter(Boolean).join(' · ');
  return { text, tone: c.left > 0 ? 'ok' : 'out' };
};

/* locked = ข้อความเหตุผล เมื่อใบเบิกเลนส์ของออเดอร์นี้เบิกไปแล้วหรือยืนยันขั้นขายแล้ว
   (GET /api/orders/:id → lens_locked) · การ์ดขึ้นเหมือนเดิมแต่ไม่มีปุ่มเปลี่ยน/ล้าง */
export function CatalogLensPicker({ picked = null, onPick, onClear = null, locked = null, lensInitial = null }) {
  const [open, setOpen] = useState(false);

  if (picked?.catalog && (!open || locked)) {
    const sub = [picked.lens_type, picked.lens_index, picked.coating].filter(Boolean).join(' · ');
    return (
      <div className="picked-item">
        <Icon name={locked ? 'lock' : 'glasses'} />
        <b>{picked.product_name}</b>
        <span className="muted" title={locked || sub}>
          {locked || [sub, picked.central !== undefined ? lensStock(picked).text : null, 'สั่งตัดตามเคส'].filter(Boolean).join(' · ')}
        </span>
        <span className="p-id">{picked.sku}</span>
        {!locked && (
          <button type="button" className="btn btn-sm btn-light" onClick={() => setOpen(true)}>เปลี่ยน</button>
        )}
        {onClear && !locked && (
          <button type="button" className="btn btn-sm btn-light" onClick={onClear}>ล้าง</button>
        )}
      </div>
    );
  }

  return (
    <>
      <LensPicker
        placeholder="ชื่อเลนส์ / ยี่ห้อ / รหัส"
        initial={lensInitial}
        fetcher={(term, params) => Promise.all([loadCatalog(), loadStock()]).then(([list, map]) => (
          searchCatalog(list, term, params).map((c) => withStock(toStockRow(c), map))
        ))}
        label={(r) => r.product_name}
        stock={lensStock}
        onPick={(r) => {
          setOpen(false);
          onPick(r);
        }}
      />
      {picked?.catalog && (
        <div className="pick-actions">
          <button type="button" className="btn btn-sm btn-light" onClick={() => setOpen(false)}>
            ยกเลิกการเปลี่ยน
          </button>
        </div>
      )}
    </>
  );
}
