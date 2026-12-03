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

    'company_name' => env('FINANCE_COMPANY_NAME', 'SL Homeo Pharma'),
];
