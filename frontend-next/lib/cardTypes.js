/**
 * ประเภทบัตรของการรับเงินด้วย Credit Card (ร้านขอ 4 ธ.ค. 2026)
 *
 * สำเนาของ api/core/CardTypes.php — รหัสคือสิ่งที่เก็บลง payments.card_type และ
 * ระบบบัญชีอ่านไปคิดค่าธรรมเนียม ห้ามเปลี่ยนรหัส แก้ได้แค่ป้าย · ด่านจริงอยู่ที่ API
 */
export const CARD_TYPES = [
  ['VISA_DOM_NONPREMIUM', 'Visa Domestic Non-Premium'],
  ['VISA_DOM_PREMIUM', 'Visa Domestic Premium'],
  ['VISA_INTL', 'Visa International'],
  ['MC_DOM_NONPREMIUM', 'Mastercard Domestic Non-Premium'],
  ['MC_DOM_PREMIUM', 'Mastercard Domestic Premium'],
  ['MC_INTL', 'Mastercard International'],
  ['JCB', 'JCB'],
  ['UNIONPAY', 'UnionPay'],
  ['AMEX', 'American Express'],
  ['DINERS', 'Diners Club'],
  ['DISCOVER', 'Discover'],
  ['LOCAL_DEBIT', 'Local Debit'],
  ['VISA_DEBIT_DOM', 'Visa Debit Domestic'],
  ['MC_DEBIT_DOM', 'Mastercard Debit Domestic'],
  ['TPN', 'TPN'],
  ['TBA_CARD', 'TBA CARD'],
  ['PROMPTCARD', 'PromptCard'],
  ['PENDING', 'ไม่ทราบประเภทบัตร (Pending Verification)'],
];

const LABEL = Object.fromEntries(CARD_TYPES);

/** วิธีชำระที่ต้องระบุประเภทบัตร — รหัสใน list_pay_type */
export const isCardMethod = (method) => method === 'Credit Card';

export const cardTypeLabel = (code) => (code ? LABEL[code] || code : '');

/* ช่องเลือกเริ่มที่ค่าว่างเสมอ — ไม่เลือกให้เอง กันพนักงานกดผ่านทั้งที่ยังไม่ได้ดูบัตร */
export const CARD_TYPE_OPTIONS = [
  ['', '— เลือกประเภทบัตร —'],
  ...CARD_TYPES.map(([v, label]) => [v, label, {
    keywords: v === 'PENDING' ? 'pending unknown ไม่รู้' : v.toLowerCase().replace(/_/g, ' '),
  }]),
];
