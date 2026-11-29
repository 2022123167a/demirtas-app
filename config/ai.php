<?php
/**
 * config/ai.php — Yapay Zekâ Yapılandırması (Varsayılan Güvenli Hal)
 *
 * Sistem şu anda harici API bağımlılığı olmadan yerleşik yerel akıllı analiz
 * motoru ile çalışmaktadır.
 */

declare(strict_types=1);

if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', 'BURAYA_API_ANAHTARI_GELECEK');
}
