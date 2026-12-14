<?php

return [
    'reviewer_user_id' => filter_var(env('XPAYOUT_SETTLEMENT_PILOT_REVIEWER_USER_ID'), FILTER_VALIDATE_INT),
    'voucher_code' => strtoupper(trim((string) env('XPAYOUT_SETTLEMENT_PILOT_VOUCHER_CODE', ''))),
];
