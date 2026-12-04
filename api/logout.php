<?php
// ==============================================================================
// LOGOUT.PHP - Hapus semua cookie
// ==============================================================================
require_once __DIR__ . '/security.php';

clear_cookie('auth_role');
clear_cookie('wali_id');
clear_cookie('csrf_token');
clear_cookie('flash_message');
clear_cookie('admin_login_time');

redirect('login.php');
?>