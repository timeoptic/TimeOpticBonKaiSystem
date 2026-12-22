"use client";

import { useEffect, useRef, useState, type ReactNode } from "react";
import Select from "@/stockmod/components/Select";
import TaskDialog from "@/stockmod/components/TaskDialog";
import { api, ApiError, type BranchRow, type Page, type ProductRow } from "@/stockmod/lib/api";
import { qs, useApi } from "@/stockmod/lib/useApi";
import { ADD_LADDER, AXIS_LADDER, CYL_LADDER, LENS_DESIGN_SEED, RX_BRANDS, SPH_LADDER, asOptions } from "@/stockmod/lib/optics";
import {
  eyesBody, eyesProblem, NEW_EYE, NO_LENS, SIDE_NAME, SIDES, withPrice,
  type Eye, type Eyes, type Lens, type Side,
} from "./eyes";
import s from "./rx-eyes.module.css";

export type OpenedOrder = { id: number; referenceDoc: string; awaitingCost: boolean };

/** กรอกเป็นคำขอจากสาขา — เลือกได้เฉพาะ `branches` ไม่มีต้นทุน */
export type EyesRequestMode = {
  branches: { id: number; name: string }[];
  defaultBranchId: number | null;
  send: (branchId: number, eyes: ReturnType<typeof eyesBody>) => Promise<void>;
};

/**
 * เปิดใบสั่ง RX ขวาและซ้ายในครั้งเดียว (ร้านขอ 22 ธ.ค. 2026) — ฟอร์มเดียวกับระบบหลัก
 *
 * เลนส์ สาขา หมายเหตุ กรอกครั้งเดียว · ค่าสายตาแยกข้างเสมอ ไม่ก็อปข้ามข้าง · บันทึกได้ข้างละใบ
 * คนละเลข · หน้าเคสของหน้าร้านและการตรวจคำขอยังใช้ `NewOrderDialog` ซึ่งทำทีละข้าง
 */
export default function RxEyesForm({
  mayCost,
  home = "",
  request = null,
  onClose,
  onSaved,
}: {
  mayCost: boolean;
  /** ชื่อร้านนี้ในช่องสาขา เมื่อเปิดใบสั่งตรง */
  home?: string;
  request?: EyesRequestMode | null;
  onClose: () => void;
  onSaved?: (orders: OpenedOrder[]) => void;
}) {
  const [eyes, setEyes] = useState<Eyes>({ right: NEW_EYE, left: NEW_EYE });
  /* `lens` ใช้กับทั้งสองข้าง จนกว่าจะเลือกว่าคนละเลนส์ */
  const [lens, setLens] = useState<Lens>(NO_LENS);
  const [leftLens, setLeftLens] = useState<Lens>(NO_LENS);
  const [split, setSplit] = useState(false);
  const [note, setNote] = useState("");
  const [branch, setBranch] = useState(request?.defaultBranchId ? String(request.defaultBranchId) : "");
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const inFlight = useRef(false);

  const both = eyes.right.on && eyes.left.on;
  const lenses = { right: lens, left: both && split ? leftLens : lens };
  const allBranches = useApi<{ branches: BranchRow[] }>(request ? null : "/branches?active=1");

  const setEye = (side: Side, part: Partial<Eye>) =>
    setEyes((was) => ({ ...was, [side]: { ...was[side], ...part } }));

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (inFlight.current) return;
    const stop = eyesProblem(eyes, lenses)
      ?? (request && branch === "" ? "เลือกก่อนว่าสั่งให้สาขาไหน" : null);
    setProblem(stop);
    if (stop !== null) return;

    inFlight.current = true;
    setBusy(true);
    const body = eyesBody(eyes, lenses, { note, branchId: branch === "" ? null : Number(branch) });
    try {
      if (request) {
        await request.send(Number(branch), body);
        return;
      }
      const { orders } = await api.post<{ orders: OpenedOrder[] }>("/rx/eyes", { eyes: body });
      onSaved?.(orders);
    } catch (err) {
      setProblem(ApiError.is(err) ? err.message : request ? "ส่งคำขอไม่สำเร็จ" : "เปิดใบสั่งไม่สำเร็จ");
      inFlight.current = false;
      setBusy(false);
    }
  }

  const which = both ? "R และ L" : eyes.right.on ? "R" : eyes.left.on ? "L" : "";

  return (
    <TaskDialog
      eyebrow={request ? "คำขอสั่งตัด RX" : "ใบสั่งตัด RX"}
      title={request ? "ขอสั่งตัด RX" : "เปิดใบสั่งใหม่"}
      onClose={onClose}
    >
      <form className="pform" onSubmit={submit} noValidate>
        <div>
          <Reveal open={both}>
            <div className={s.segWrap}>
              <div className={s.seg} role="radiogroup" aria-label="เลนส์ของตาขวาและตาซ้าย">
                {([[false, "เลนส์เดียวกัน"], [true, "คนละเลนส์"]] as const).map(([value, label]) => (
                  <label key={label} className={s.segItem}>
                    <input
                      type="radio"
                      name="rx-split"
                      className="sr-only"
                      checked={split === value}
                      disabled={busy}
                      onChange={() => {
                        setSplit(value);
                        // ครั้งแรกเริ่มจากเลนส์ของ R · สลับกลับไปมาไม่ลบที่แก้ของ L ไว้
                        if (value && [leftLens.brand, leftLens.model, leftLens.design].every((v) => v === "")) setLeftLens(lens);
                      }}
                    />
                    {label}
                  </label>
                ))}
              </div>
            </div>
          </Reveal>
          <LensFields
            id="rx-lens"
            side={both && split ? "right" : null}
            lens={lens}
            setLens={setLens}
            onPrice={(p) => setEyes((was) => withPrice(was, "right", p))}
            busy={busy}
          />
          <Reveal open={both && split}>
            <div className={s.lensNext}>
              <LensFields
                id="rx-lens-l"
                side="left"
                lens={leftLens}
                setLens={setLeftLens}
                onPrice={(p) => setEye("left", { price: p, ownPrice: true })}
                busy={busy}
              />
            </div>
          </Reveal>
        </div>

        <fieldset className={s.set}>
          <legend className={s.head}>ค่าสายตาและราคา</legend>
          {SIDES.map((side) => (
            <EyeCard
              key={side}
              side={side}
              eye={eyes[side]}
              mayCost={mayCost && request === null}
              busy={busy}
              set={(part) => setEye(side, part)}
              setPrice={(p) => setEyes((was) => withPrice(was, side, p))}
            />
          ))}
          <p className="field__help">AX ใส่เมื่อมี CYL · ADD เฉพาะเลนส์โปรเกรสซีฟ/สองชั้น · ราคาเป็นราคาต่อข้าง</p>
        </fieldset>

        <div className="pform__grid">
          <div className="field">
            <label className="field__label" htmlFor="rx-eyes-branch">สาขาที่สั่ง</label>
            <Select
              id="rx-eyes-branch"
              value={branch}
              onChange={setBranch}
              disabled={busy || (request === null && allBranches.status !== "ready")}
              placeholder="เลือกสาขา"
              options={[
                ...(request ? [] : [{ value: "", label: home }]),
                ...(request ? request.branches : (allBranches.data?.branches ?? [])).map((b) => ({
                  value: String(b.id),
                  label: b.name,
                })),
              ]}
            />
          </div>
          <div className="field">
            <label className="field__label" htmlFor="rx-eyes-note">หมายเหตุ</label>
            <input
              id="rx-eyes-note"
              className="input"
              value={note}
              onChange={(e) => setNote(e.target.value)}
              placeholder="เลขออเดอร์ หรือชื่อลูกค้า เช่น 61246"
              maxLength={400}
              disabled={busy}
              autoComplete="off"
            />
          </div>
        </div>

        {/* ติดขอบล่างของกล่อง — ฟอร์มยาวกว่าจอ ปุ่มกับข้อความเตือนต้องเห็นทุกครั้งที่กดบันทึก */}
        <div className={s.foot}>
          {problem ? (
            <div className="notice notice--error" role="alert">
              {problem}
            </div>
          ) : null}
          <div className="wizard__nav">
            <button type="button" className="btn btn--quiet" onClick={onClose} disabled={busy}>
              ยกเลิก
            </button>
            <button type="submit" className="btn btn--primary" disabled={busy}>
              {busy ? "กำลังบันทึก…" : `${request ? "ส่งคำขอ" : "เปิดใบ"} ${which}`.trim()}
            </button>
          </div>
        </div>
      </form>
    </TaskDialog>
  );
}

function EyeCard({
  side, eye, mayCost, busy, set, setPrice,
}: {
  side: Side;
  eye: Eye;
  mayCost: boolean;
  busy: boolean;
  set: (part: Partial<Eye>) => void;
  setPrice: (price: string) => void;
}) {
  const id = `rx-${side}`;
  const boxes = [
    ["SPH", "sph", SPH_LADDER],
    ["CYL", "cyl", CYL_LADDER],
    ["AX", "axis", AXIS_LADDER],
    ["ADD", "add", ADD_LADDER],
  ] as const;
  return (
    <div className={s.card} role="group" aria-label={SIDE_NAME[side]}>
      <label className={s.check}>
        <input type="checkbox" checked={eye.on} disabled={busy} onChange={(e) => set({ on: e.target.checked })} />
        <strong>{SIDE_NAME[side]}</strong>
      </label>
      <Reveal open={eye.on}>
        <div className={s.eyeFields}>
          <div className={s.powers}>
            {boxes.map(([label, key, ladder]) => (
              <div key={key} className="field">
                <label className="field__label" htmlFor={`${id}-${key}`}>{label}</label>
                <Select
                  id={`${id}-${key}`}
                  value={eye[key]}
                  onChange={(v) => set({ [key]: v })}
                  disabled={busy}
                  placeholder="—"
                  options={asOptions(ladder)}
                />
              </div>
            ))}
          </div>
          <div className={mayCost ? s.pair : undefined}>
            <div className="field">
              <label className="field__label" htmlFor={`${id}-price`}>ราคาขาย (฿)</label>
              <input id={`${id}-price`} className="input" inputMode="decimal" value={eye.price}
                onChange={(e) => setPrice(e.target.value)} disabled={busy} autoComplete="off" />
            </div>
            {mayCost ? (
              <div className="field">
                <label className="field__label" htmlFor={`${id}-cost`}>ต้นทุน (฿) เว้นได้</label>
                <input id={`${id}-cost`} className="input" inputMode="decimal" value={eye.cost}
                  onChange={(e) => set({ cost: e.target.value })} disabled={busy} autoComplete="off" />
              </div>
            ) : null}
          </div>
        </div>
      </Reveal>
    </div>
  );
}

/**
 * กางออก/หุบเข้าแบบนุ่ม · เนื้อหาอยู่ต่อหลังหุบ (ค่าที่กรอกไม่หาย) แต่ `inert` กดหรือโฟกัสไม่ได้ ·
 * ยังไม่เคยเปิดก็ไม่ต้องสร้าง (ฟอร์มเลนส์ L โหลดข้อมูลเอง) · ห้ามใส่ transform ที่นี่: รายการของ
 * Select เป็น position: fixed จะไปเกาะผิดที่
 */
function Reveal({ open, children }: { open: boolean; children: ReactNode }) {
  const [seen, setSeen] = useState(open);
  if (open && !seen) setSeen(true);
  if (!seen) return null;
  return (
    <div className={`${s.reveal} ${open ? s.revealOpen : ""}`} inert={!open}>
      <div>{children}</div>
    </div>
  );
}

/** แบรนด์ รุ่น ชนิดเลนส์ + ช่องค้นหาเลนส์ที่เคยสั่ง (เติมเลนส์และราคา ไม่เติมค่าสายตา) */
function LensFields({
  id, side, lens, setLens, onPrice, busy,
}: {
  id: string;
  /** null = เลนส์เดียวใช้ทั้งสองข้าง */
  side: Side | null;
  lens: Lens;
  setLens: (l: Lens) => void;
  onPrice: (price: string) => void;
  busy: boolean;
}) {
  const [text, setText] = useState("");
  const [ask, setAsk] = useState("");
  useEffect(() => {
    const t = setTimeout(() => setAsk(text.trim()), 250);
    return () => clearTimeout(t);
  }, [text]);
  /* รอให้พิมพ์ก่อนค่อยโหลด (ร้านแจ้ง 3 พ.ย. 2026: โหลดล่วงหน้าตอนเปิดฟอร์มแล้วเว็บช้า) */
  const models = useApi<Page<ProductRow>>(ask ? `/products${qs({ make: "rx", type: "Lens", q: ask, per: 100 })}` : null);
  // ผลชุดก่อนค้างไว้ระหว่างโหลดชุดใหม่ ไม่งั้นรายการกะพริบว่างทุกตัวอักษรที่พิมพ์
  const [rows, setRows] = useState<ProductRow[]>([]);
  useEffect(() => {
    if (!ask) setRows([]);
    else if (models.status === "ready") setRows(models.data.rows);
  }, [ask, models.status, models.data]);

  const hints = useApi<{ brands: string[]; values: Record<string, string[]> }>("/products/hints?type=Lens");
  const offer = (seed: readonly string[], had: string[] | undefined) =>
    asOptions([...new Set([...seed, ...(had ?? [])].map((v) => v.trim()).filter(Boolean))]);

  const composed = useApi<{ name: string }>(
    [lens.brand, lens.model, lens.design].some((v) => v.trim() !== "")
      ? `/products/compose-name${qs({ type: "Lens", custom: "1", brand: lens.brand, model: lens.model, lens_design: lens.design })}`
      : null,
  );

  const fields = [
    ["brand", "แบรนด์", "พิมพ์แบรนด์ หรือเลือกจากที่เคยสั่ง", offer(RX_BRANDS, hints.data?.brands)],
    ["model", "รุ่น", "HiVision · SmartLife · Varilux X", offer([], hints.data?.values?.model)],
    ["design", "ชนิดเลนส์", "Single · Progressive · Bifocal", offer(LENS_DESIGN_SEED, hints.data?.values?.lens_design)],
  ] as const;

  return (
    <fieldset className={`${s.set} ${s.lens} ${side ? s.lensCard : ""}`}>
      <legend className="sr-only">{side ? `เลนส์ ${SIDE_NAME[side]}` : "เลนส์ที่สั่ง"}</legend>
      <div className={s.head} aria-hidden="true">
        {side ? <span className={s.badge}>{side === "right" ? "R" : "L"}</span> : null}
        <span key={side ?? "one"}>{side === null ? "เลนส์ที่สั่ง" : side === "right" ? "เลนส์ตาขวา" : "เลนส์ตาซ้าย"}</span>
      </div>
      <div className="field">
        <label className="field__label" htmlFor={`${id}-copy`}>ค้นหาเลนส์ที่เคยสั่ง</label>
        <Select
          id={`${id}-copy`}
          value=""
          onChange={(v) => {
            const r = rows.find((x) => String(x.id) === v);
            if (!r) return;
            setLens({ brand: r.brand ?? "", model: r.model ?? "", design: r.lensDesign ?? "" });
            if (r.basePrice > 0) onPrice(String(r.basePrice));
          }}
          onQuery={setText}
          disabled={busy}
          placeholder="พิมพ์ชื่อรุ่น · SKU · แบรนด์"
          options={rows.map((r) => ({ value: String(r.id), label: r.name, keywords: `${r.sku} ${r.brand ?? ""}` }))}
        />
        {ask && models.status === "error" ? (
          <p className="field__help" role="alert">
            โหลดรายการเลนส์ไม่สำเร็จ ({models.error}){" "}
            <button type="button" className="btn btn--small" onClick={models.reload}>ลองใหม่</button>
          </p>
        ) : (
          <span className="field__help">เลือกแล้วเติมเลนส์และราคาให้ — เว้นไว้ก็ได้</span>
        )}
      </div>
      <div className="pform__grid">
        {fields.map(([key, label, placeholder, options]) => (
          <div key={key} className="field">
            <label className="field__label" htmlFor={`${id}-${key}`}>{label}</label>
            <Select
              free
              id={`${id}-${key}`}
              value={lens[key]}
              onChange={(v) => setLens({ ...lens, [key]: v })}
              disabled={busy}
              placeholder={placeholder}
              options={options}
            />
          </div>
        ))}
      </div>
      {composed.status === "ready" && composed.data.name !== "" ? (
        <p className="field__help">จะถูกบันทึกเป็น: {composed.data.name}</p>
      ) : null}
    </fieldset>
  );
}
