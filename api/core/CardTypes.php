<?php
/**
 * ประเภทบัตรของการรับเงินด้วย Credit Card (ร้านขอ 4 ธ.ค. 2026)
 *
 * หน้ารับเงินเก็บแค่ "บัตรประเภทไหน" ต่อรายการรับเงินหนึ่งรายการ (payments.card_type) ·
 * ไม่คิดค่าธรรมเนียม ไม่แตะยอด — ระบบบัญชีกับแดชบอร์ดรายได้อ่านรหัสนี้ไปคิดทีหลัง
 * จึงเก็บเป็นรหัสคงที่ ไม่ใช่ป้าย (ป้ายเปลี่ยนคำได้ รหัสห้ามเปลี่ยน)
 *
 * ไม่เก็บเลขบัตรหรือข้อมูลบัตรใด ๆ · ลำดับคือลำดับในช่องเลือก · หน้าเว็บมีสำเนาที่
 * frontend-next/lib/cardTypes.js — แก้ที่นี่ต้องแก้ที่นั่นด้วย
 */
declare(strict_types=1);

const CARD_TYPES = [
    'VISA_DOM_NONPREMIUM' => 'Visa Domestic Non-Premium',
    'VISA_DOM_PREMIUM'    => 'Visa Domestic Premium',
    'VISA_INTL'           => 'Visa International',
    'MC_DOM_NONPREMIUM'   => 'Mastercard Domestic Non-Premium',
    'MC_DOM_PREMIUM'      => 'Mastercard Domestic Premium',
    'MC_INTL'             => 'Mastercard International',
    'JCB'                 => 'JCB',
    'UNIONPAY'            => 'UnionPay',
    'AMEX'                => 'American Express',
    'DINERS'              => 'Diners Club',
    'DISCOVER'            => 'Discover',
    'LOCAL_DEBIT'         => 'Local Debit',
    'VISA_DEBIT_DOM'      => 'Visa Debit Domestic',
    'MC_DEBIT_DOM'        => 'Mastercard Debit Domestic',
    'TPN'                 => 'TPN',
    'TBA_CARD'            => 'TBA CARD',
    'PROMPTCARD'          => 'PromptCard',
    'PENDING'             => 'ไม่ทราบประเภทบัตร (Pending Verification)',
];

/** วิธีชำระที่ต้องระบุประเภทบัตร — รหัสใน list_pay_type */
const CARD_METHODS = ['Credit Card'];

function isCardMethod(?string $method): bool
{
    return in_array((string) $method, CARD_METHODS, true);
}

/** รหัสที่ส่งมา → รหัสที่ถูกต้อง หรือ null ถ้าว่าง · รหัสที่ไม่รู้จักตอบ 400 */
function cardTypeOr(mixed $raw): ?string
{
    $v = trim((string) ($raw ?? ''));
    if ($v === '') {
        return null;
    }
    if (!array_key_exists($v, CARD_TYPES)) {
        bad('ประเภทบัตรไม่ถูกต้อง');
    }
    return $v;
}
