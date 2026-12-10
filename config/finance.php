<?php

/*
| Company → distributor receivables (stock transfer invoices and the payments
| distributors make against them). Separate from shop receivables (invoices/payments).
*/
return [

    // Days after dispatch before a transfer invoice is due, for distributors without their own terms.
    'default_payment_terms_days' => (int) env('FINANCE_PAYMENT_TERMS_DAYS', 30),

    // Payment proof uploads (screenshot of UPI / bank slip / cheque scan). Stored privately, served only to finance users.
    'proof_disk' => env('FINANCE_PROOF_DISK', 'local'),
    'proof_max_kb' => 5120,
    'proof_mimes' => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],

    // Methods that must carry a transaction ID / UTR / cheque number.
    'reference_required' => ['upi', 'bank_transfer', 'cheque'],

    // Payment date may not be in the future, nor older than this.
    'max_backdate_days' => 730,

    // Country code prefixed to 10-digit mobile numbers for WhatsApp click-to-chat.
    'whatsapp_country_code' => '91',

    'company_name' => env('FINANCE_COMPANY_NAME', 'SL Homoeo Pharma'),

    // Letterhead printed on invoices and receipts.
    'company_address' => env('FINANCE_COMPANY_ADDRESS', '364, Atul Plaza, Near Post Office Chauraha, Sultanpur - 228001'),
    // GST % that can be chosen for a whole invoice (transfer form, distributor invoice).
    'gst_rates' => [0, 5, 12, 18, 28],

    'company_gstin' => env('FINANCE_COMPANY_GSTIN', '09CJQPA4966A1Z5'),
    'drug_licence_no' => env('FINANCE_DRUG_LICENCE_NO', '2022/03'),
    'company_mobile' => env('FINANCE_COMPANY_MOBILE', '9112566707'),
    'company_web' => env('FINANCE_COMPANY_WEB', 'Slhomoeopharma.com'),

    // HSN code printed against every line on invoices (homoeopathic medicaments).
    'hsn_code' => env('INVOICE_HSN_CODE', '30049014'),

    // Printed at the foot of invoices SL Homoeo Pharma raises (transfer / distributor invoices).
    'bank_details' => env('INVOICE_BANK_DETAILS', 'A/C- 05690200002639 / IFSC- BARB0SULTAN / Branch- Sultanpur'),
    'upi_id' => env('INVOICE_UPI_ID', 'aabhiarjun8090@ybl'),
    'jurisdiction' => env('INVOICE_JURISDICTION', 'SULTANPUR'),
    'interest_rate' => env('INVOICE_INTEREST_RATE', '18'),
];
