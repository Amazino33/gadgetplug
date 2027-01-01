<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Discounts from tills without approval tokens
    |--------------------------------------------------------------------------
    |
    | A till keeps the JavaScript it loaded until it is reloaded, and every sale
    | goes through the offline queue — so for a while after a deploy, tills
    | built before discount approval tokens existed are still selling. Until
    | this date (inclusive, Y-m-d), a discounted sale from such a till is
    | accepted with no approver recorded rather than refused after the goods
    | have left. Set it to an empty value to refuse them outright.
    |
    | Only tills that never send the approval field at all are let through. A
    | till that sends it is always held to it.
    |
    */

    'legacy_discount_until' => env('POS_LEGACY_DISCOUNT_UNTIL', '2027-01-31'),

];
