'use client';
/**
 * ช่อง "ประเภทบัตร *" — โผล่ใต้วิธีชำระเมื่อเลือก Credit Card (ร้านขอ 4 ธ.ค. 2026)
 *
 * ใช้ Select ตัวเดียวกับทั้งแอปแบบค้นหาได้ · เริ่มที่ค่าว่างเสมอ ไม่เลือกให้เอง ·
 * เก็บแค่ประเภทบัตร ไม่คิดค่าธรรมเนียม ไม่แสดงเปอร์เซ็นต์ ไม่แตะยอดเงิน
 *
 * `band` = แถบสีเขียวอ่อนเต็มความกว้าง (ฟอร์มรับเงินใหม่) · ไม่ใส่ = ช่องธรรมดาในคอลัมน์
 */
import { Select } from './Selects.jsx';
import { Icon } from './Icon.jsx';
import { CARD_TYPE_OPTIONS } from '../lib/cardTypes.js';

const HINT = <>หากไม่ทราบประเภทบัตร<br />ให้เลือก “ไม่ทราบประเภทบัตร (Pending Verification)”</>;

export function CardTypeField({ id = 'card-type', value, onChange, band = false }) {
  const select = (
    <Select
      id={id}
      options={CARD_TYPE_OPTIONS}
      value={value}
      onChange={(e) => onChange(e.target.value)}
      search="พิมพ์ค้นหา เช่น visa, jcb, debit"
      aria-label="ประเภทบัตร"
    />
  );
  if (band) {
    return (
      <div className="card-type-field card-type-band">
        <label htmlFor={id} className="card-type-label"><Icon name="card" /> ประเภทบัตร *</label>
        <div className="card-type-select">{select}</div>
        <p className="card-type-hint"><Icon name="info" /><span>{HINT}</span></p>
      </div>
    );
  }
  return (
    <div className="card-type-field">
      <label htmlFor={id}>ประเภทบัตร *</label>
      <div style={{ maxWidth: 380 }}>{select}</div>
      {value ? null : <small className="muted" style={{ display: 'block', marginTop: 4 }}>ไม่ทราบประเภท เลือก “ไม่ทราบประเภทบัตร (Pending Verification)”</small>}
    </div>
  );
}
