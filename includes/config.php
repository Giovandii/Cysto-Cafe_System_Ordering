<?php
/**
 * ==============================================================================
 * KONFIGURASI SISTEM & KREDENSIAL APLIKASI
 * Lokasi File: includes/config.php
 * Proyek     : Sistem Informasi Kafe (Cysto Cafe) - PBL
 * ==============================================================================
 * File ini memusatkan seluruh konfigurasi database dan kredensial API Midtrans.
 * ==============================================================================
 */

return [
    // -------------------------------------------------------------------------
    // 1. KONEKSI BASIS DATA (POSTGRESQL)
    // -------------------------------------------------------------------------
    'db_host' => getenv('DB_HOST') ?: '',
    'db_port' => getenv('DB_PORT') ?: '',
    'db_name' => getenv('DB_NAME') ?: '',
    'db_user' => getenv('DB_USER') ?: '',
    'db_pass' => getenv('DB_PASS') ?: '',

    // -------------------------------------------------------------------------
    // 2. KREDENSIAL MIDTRANS PAYMENT GATEWAY (MODE SANDBOX)
    // -------------------------------------------------------------------------
    'midtrans_server_key' => getenv('MIDTRANS_SERVER_KEY') ?: '',
    'midtrans_client_key' => getenv('MIDTRANS_CLIENT_KEY') ?: '',
    'midtrans_is_production' => filter_var(
    getenv('MIDTRANS_IS_PRODUCTION') ?: 'false',
    FILTER_VALIDATE_BOOLEAN)
];
