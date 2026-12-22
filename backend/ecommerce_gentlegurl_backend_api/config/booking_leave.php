<?php

return [
    /*
     * Reject leave / off-day requests that overlap an existing pending or approved
     * request for the same staff (and branch). Applies to staff applications,
     * admin "Create Off Days" (/booking/leave-calendar), date changes and transfers.
     *
     * Disabled by default (business decision). Infra can re-enable with
     * BOOKING_LEAVE_OVERLAP_CHECK=true in .env (then `php artisan config:clear`).
     */
    'overlap_check_enabled' => (bool) env('BOOKING_LEAVE_OVERLAP_CHECK', false),
];
