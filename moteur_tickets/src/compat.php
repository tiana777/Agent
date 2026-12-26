<?php
/**
 * POS - Remplaçants des fonctions retirées ou dépréciées de PHP.
 * pos_utf8_encode() / pos_utf8_decode() sont dépréciées depuis PHP 8.2 : même conversion ISO-8859-1 <-> UTF-8 via mbstring.
 */
if (!function_exists('pos_utf8_encode')) {
    function pos_utf8_encode($str)
    {
        return mb_convert_encoding((string)$str, 'UTF-8', 'ISO-8859-1');
    }
}
if (!function_exists('pos_utf8_decode')) {
    function pos_utf8_decode($str)
    {
        return mb_convert_encoding((string)$str, 'ISO-8859-1', 'UTF-8');
    }
}
