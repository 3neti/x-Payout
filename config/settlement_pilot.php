<?php

return [
    'reviewer_user_id' => filter_var(env('XPAYOUT_SETTLEMENT_PILOT_REVIEWER_USER_ID'), FILTER_VALIDATE_INT),
];
