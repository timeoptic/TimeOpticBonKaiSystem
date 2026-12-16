'use client';
/**
 * Prescription Validation — ชิ้นส่วนบนหน้าขาย (ฟอร์มออเดอร์)
 *
 *  - RxFinalRef    ค่าสายตา FINAL PRESCRIPTION ของเคส โชว์เหนือช่องค้นหาเลนส์แต่ละข้าง
 *  - RxStatus      ผลตรวจเลนส์ที่เลือก: เขียว ตรง · แดง ไม่ตรง · ส้ม ข้อมูลไม่พอตรวจ
 *  - RxConfirmModal กล่อง "ค่าสายตาไม่ตรงกับ Final Prescription" — ตารางเทียบ เหตุผล ผู้อนุมัติ
 *
 * ตัวเทียบไม่ได้อยู่ที่นี่ — ผลมาจาก POST /api/orders/rx-check (api/services/RxMatch.php)
 * ตัวเดียวกับที่ POST/PUT /api/orders ใช้ตรวจก่อนบันทึก ที่นี่แค่แสดงผลและเก็บคำยืนยัน
 */
import { useEffect, useState } from 'react';
import { Icon } from './Icon.jsx';
import { EmployeeSelect } from './Selects.jsx';
import { useMeta } from '../contexts/MetaContext.jsx';
import s from './RxValidation.module.css';

export const SIDE_LABEL = { r: 'เลนส์ขวา (R)', l: 'เลนส์ซ้าย (L)' };
const FIELD_LABEL = { sph: 'SPH', cyl: 'CYL', axis: 'AXIS', add: 'ADD' };

/** ค่าที่ไม่มี แสดงเป็นขีด — ไม่เติม 0.00 ให้ดูเหมือนมีคนกรอก */
const show = (v) => (v === null || v === undefined || v === '' ? '—' : v);

/** เหนือช่องค้นหาเลนส์ของแต่ละข้าง */
export function RxFinalRef({ check, side, loading }) {
  if (loading && !check) {
    return <div className={`${s.ref} ${s.refMuted}`}>กำลังอ่านค่า Final Prescription…</div>;
  }
  if (!check) return null;
  const f = check.final;
  if (!f) {
    return (
      <div className={`${s.ref} ${s.refMissing}`} role="note">
        <Icon name="warning" />
        <span>เคสนี้ยังไม่มี Final Prescription — ระบบตรวจค่าสายตาของเลนส์ไม่ได้ ต้องยืนยันก่อนบันทึก</span>
      </div>
    );
  }
  const e = f[side] || {};
  return (
    <div className={s.ref} aria-label={`Final Prescription ${side.toUpperCase()}`}>
      <span className={s.refHead}>Final ({side.toUpperCase()})</span>
      <span className={s.refVal}>SPH <b>{show(e.sph)}</b></span>
      <span className={s.refVal}>CYL <b>{show(e.cyl)}</b></span>
      <span className={s.refVal}>AXIS <b>{show(e.axis)}</b></span>
      <span className={s.refVal}>ADD <b>{show(e.add)}</b></span>
      <span className={s.refMuted}>· Test For {f.test_for || 'ไม่ระบุ'}</span>
    </div>
  );
}

/**
 * ผลตรวจของข้างหนึ่ง · `confirmation` = คำยืนยันที่ยังใช้ได้ (ลายนิ้วมือตรงกับผลนี้)
 * onReview เปิดกล่องยืนยันอีกครั้ง
 */
export function RxStatus({ result, checking, confirmation, onReview }) {
  if (checking) {
    return <div className={`${s.status} ${s.checking}`}><span className="spin" /> กำลังตรวจค่าสายตากับ Final…</div>;
  }
  if (!result) return null;
  if (result.status === 'match') {
    return (
      <div className={`${s.status} ${s.match}`} role="status">
        <Icon name="checkCircle" /> ค่าสายตาตรงกับ Final
      </div>
    );
  }
  if (confirmation) {
    return (
      <div className={`${s.status} ${s.confirmed}`} role="status">
        <Icon name="userCheck" />
        <span>
          ยืนยันใช้ค่าอื่นแล้ว
          <small>{` · อนุมัติโดย ${confirmation.approver_name || '—'} · เหตุผล: ${confirmation.reason || '—'}`}</small>
        </span>
        <button type="button" className={`btn btn-sm btn-light ${s.statusAction}`} onClick={onReview}>ดูรายละเอียด</button>
      </div>
    );
  }
  const insufficient = result.status === 'insufficient';
  return (
    <div className={`${s.status} ${insufficient ? s.insufficient : s.mismatch}`} role="alert">
      <Icon name={insufficient ? 'warning' : 'xCircle'} />
      <span>
        {insufficient ? 'ข้อมูลไม่พอตรวจกับ Final' : 'ค่าสายตาไม่ตรงกับ Final'}
        <small> — ต้องยืนยันก่อนบันทึก</small>
      </span>
      <button type="button" className={`btn btn-sm ${s.statusAction}`} onClick={onReview}>ตรวจสอบ / ยืนยัน</button>
    </div>
  );
}

/**
 * กล่องยืนยันใช้ค่าอื่น
 *
 * onBack    "กลับไปเลือกเลนส์" — หน้าขายเอาเลนส์ข้างนี้ออกให้เลือกใหม่
 * onConfirm({ reason, approver_employee_id, approver_name }) — ยังไม่บันทึกอะไร ด่านจริงคือตอนบันทึกออเดอร์
 * onClose   ปิดไว้ก่อน (ยังไม่ยืนยัน สถานะยังแดง/ส้ม และบันทึกไม่ได้)
 */
export function RxConfirmModal({ side, result, check, confirmation, onBack, onConfirm, onClose }) {
  const { meta } = useMeta();
  const [reason, setReason] = useState(confirmation?.reason || '');
  const [approver, setApprover] = useState(confirmation?.approver_employee_id ? String(confirmation.approver_employee_id) : '');

  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Escape') onClose(); };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [onClose]);

  if (!result) return null;
  const insufficient = result.status === 'insufficient';
  const ready = reason.trim() !== '' && approver !== '';
  const lensName = result.lens?.name || (result.lens?.kind === 'rx' ? 'เลนส์สั่งตัด RX' : 'เลนส์จากสต็อก');

  const confirm = () => {
    if (!ready) return;
    const emp = (meta.employees || []).find((e) => String(e.id) === approver);
    onConfirm({
      reason: reason.trim(),
      approver_employee_id: Number(approver),
      approver_name: emp?.employee_name || '',
    });
  };

  return (
    <div className="modal-back" onClick={(e) => { if (e.target === e.currentTarget) onClose(); }}>
      <div className="modal wide" role="dialog" aria-modal="true" aria-labelledby="rxv-title">
        <h3 id="rxv-title">ค่าสายตาไม่ตรงกับ Final Prescription</h3>
        <div className="m-body">
          <div className={s.side}>
            <Icon name="eye" /> {SIDE_LABEL[side]} — {lensName}
            {result.lens?.sku ? <span className="badge gray">SKU {result.lens.sku}</span> : null}
          </div>
          {insufficient ? (
            <p className={s.lead}>
              ข้อมูลไม่พอตรวจความถูกต้อง — ระบบจึงไม่ถือว่าค่าตรงกัน
            </p>
          ) : null}

          {result.rows?.length ? (
            <table className={s.table}>
              <thead>
                <tr>
                  <th>ค่า</th>
                  <th>Final{check?.final?.test_for ? ` (${check.final.test_for})` : ''}</th>
                  <th>เลนส์ที่เลือก</th>
                </tr>
              </thead>
              <tbody>
                {result.rows.map((r) => {
                  const cls = r.diff === true ? s.diff : (r.diff === null ? s.unknown : '');
                  return (
                    <tr key={r.field}>
                      <td>{FIELD_LABEL[r.field] || r.field}</td>
                      <td className={cls}>{show(r.final)}</td>
                      <td className={cls}>{show(r.lens)}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          ) : null}

          {result.notes?.length ? (
            <ul className={s.notes}>
              {result.notes.map((n) => <li key={n}>{n}</li>)}
            </ul>
          ) : null}

          <p className={s.ask}>ต้องการใช้ค่าอื่นที่ไม่ตรงกับ Final หรือไม่?</p>
          <div className={s.fields}>
            <div className={s.full}>
              <label htmlFor="rxv-reason">เหตุผล (บังคับ)</label>
              <textarea
                id="rxv-reason"
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder="เช่น ลูกค้าขอใช้ค่าเดิม / แพทย์สั่งปรับค่า / ไม่มีเลนส์ค่านี้ในสต็อก"
                maxLength={500}
              />
            </div>
            <div>
              <label htmlFor="rxv-approver">ผู้อนุมัติ (บังคับ)</label>
              <EmployeeSelect
                id="rxv-approver"
                value={approver}
                onChange={(e) => setApprover(String(e.target.value || ''))}
                blank="— เลือกผู้อนุมัติ —"
              />
            </div>
          </div>
        </div>
        <div className="m-foot">
          <button type="button" className="btn btn-light" onClick={onBack}>
            <Icon name="arrowLeft" /> กลับไปเลือกเลนส์
          </button>
          <button type="button" className="btn btn-danger" onClick={confirm} disabled={!ready}>
            <Icon name="check" /> ยืนยันใช้ค่าอื่น
          </button>
        </div>
      </div>
    </div>
  );
}
