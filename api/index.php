<?php
declare(strict_types=1);
// Vercel serves the Supabase-backed API; local XAMPP uses the MySQL API directly.
if (getenv('SUPABASE_URL') && getenv('SUPABASE_PUBLISHABLE_KEY')) {
    require dirname(__DIR__) . '/supabase_api.php';
    exit;
}
require dirname(__DIR__) . '/api.php';
