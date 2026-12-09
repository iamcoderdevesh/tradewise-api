<?php

use Carbon\Carbon;

if (! function_exists('format_ist')) {
    /**
     * Format a DateTime to ISO 8601 in Asia/Kolkata timezone (+05:30 offset).
     */
    function format_ist(?\DateTimeInterface $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return Carbon::instance($date)->setTimezone('Asia/Kolkata')->toIso8601String();
    }
}