<?php
require dirname(__DIR__) . '/app/bootstrap.php';
if (is_post()) {
    verify_csrf();
    audit('admin_logout');
}
$_SESSION = [];
session_regenerate_id(true);
flash('info', 'You have signed out.');
redirect('admin/index.php');
