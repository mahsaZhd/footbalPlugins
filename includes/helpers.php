<?php
/**
 * General helper functions for Sport Predictor Plugin
 */

if ( ! function_exists('sp_translate_status') ) {
    function sp_translate_status($status) {
        $map = [
            'pending'   => 'در انتظار',
            'completed' => 'تمام شده',
            'live'      => 'در حال برگزاری',
        ];

        return $map[$status] ?? $status;
    }
}
