import type { RxDraft } from "@/app/stock/(shell)/rx/page";

/** ขวาและซ้ายของลูกค้าคนเดียวในฟอร์มเดียว (ร้านขอ 22 ธ.ค. 2026) — ตรวจและแปลงเป็นบอดี้ ไม่มี React */
export type Side = "right" | "left";
export const SIDES: readonly Side[] = ["right", "left"];
export const SIDE_NAME: Record<Side, string> = { right: "R ตาขวา", left: "L ตาซ้าย" };

export type Lens = { brand: string; model: string; design: string };
export const NO_LENS: Lens = { brand: "", model: "", design: "" };

export type Eye = {
  on: boolean;
  sph: string;
  cyl: string;
  axis: string;
  add: string;
  price: string;
  cost: string;
  /** แก้ราคาข้างนี้เองแล้ว — ไม่ตามราคาของอีกข้างอีก */
  ownPrice: boolean;
};
/* ค่าสายตาเริ่มที่ว่าง ไม่ใช่ 0.00 — ช่องที่ลืมกรอกต้องเห็นว่าลืม */
export const NEW_EYE: Eye = { on: true, sph: "", cyl: "", axis: "", add: "", price: "", cost: "", ownPrice: false };

export type Eyes = Record<Side, Eye>;
export type Lenses = Record<Side, Lens>;

const blank = (l: Lens) => [l.brand, l.model, l.design].every((v) => v.trim() === "");
const badMoney = (v: string) => v.trim() !== "" && !/^\d{1,10}(\.\d{1,2})?$/.test(v.trim());

/** ใส่ราคาข้างหนึ่ง อีกข้างที่ยังไม่เคยแก้เองได้ราคาเดียวกัน */
export function withPrice(eyes: Eyes, side: Side, price: string): Eyes {
  const other: Side = side === "right" ? "left" : "right";
  return {
    ...eyes,
    [side]: { ...eyes[side], price, ownPrice: true },
    [other]: eyes[other].ownPrice ? eyes[other] : { ...eyes[other], price },
  } as Eyes;
}

/** สิ่งแรกที่ยังขาด · null = ส่งได้ — กติกาเดียวกับ `Rx::checkEyes` ที่ API */
export function eyesProblem(eyes: Eyes, lenses: Lenses): string | null {
  const sides = SIDES.filter((x) => eyes[x].on);
  if (sides.length === 0) return "เลือกอย่างน้อยหนึ่งข้าง";
  for (const x of sides) {
    if (blank(lenses[x])) {
      return "บอกก่อนว่าสั่งเลนส์อะไร — กรอกอย่างน้อยหนึ่งช่อง แบรนด์ รุ่น หรือชนิดเลนส์"
        + (lenses.right === lenses.left ? "" : ` (${SIDE_NAME[x]})`);
    }
  }
  for (const x of sides) {
    const e = eyes[x];
    if (e.sph === "") return `${SIDE_NAME[x]}: ใส่ SPH ก่อน (ไม่มีค่าให้เลือก 0.00)`;
    if (e.cyl !== "" && Number(e.cyl) !== 0 && e.axis === "") return `${SIDE_NAME[x]}: มี CYL ต้องใส่ AX`;
    if (badMoney(e.price)) return `${SIDE_NAME[x]}: ราคาขายต้องเป็นตัวเลข ทศนิยมไม่เกินสองตำแหน่ง`;
    if (badMoney(e.cost)) return `${SIDE_NAME[x]}: ต้นทุนต้องเป็นตัวเลข ทศนิยมไม่เกินสองตำแหน่ง`;
  }
  return null;
}

/** บอดี้ข้างละใบ ขวาก่อนซ้าย */
export function eyesBody(
  eyes: Eyes,
  lenses: Lenses,
  shared: { note: string; branchId: number | null },
): (RxDraft & { eye_side: Side; unit_cost: string | null })[] {
  const t = (v: string) => v.trim() || null;
  return SIDES.filter((x) => eyes[x].on).map((x) => ({
    brand: t(lenses[x].brand),
    lens_model: t(lenses[x].model),
    lens_design: t(lenses[x].design),
    eye_side: x,
    sph: t(eyes[x].sph),
    cyl: t(eyes[x].cyl),
    axis: t(eyes[x].axis),
    add: t(eyes[x].add),
    sale_price: t(eyes[x].price),
    unit_cost: t(eyes[x].cost),
    note: t(shared.note),
    branch_id: shared.branchId,
  }));
}
