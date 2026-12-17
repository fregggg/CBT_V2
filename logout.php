<?php
/** Candidate sign out. */
require __DIR__ . '/app/bootstrap.php';
if (is_post()) {
    verify_csrf();
}
$_SESSION = [];
session_regenerate_id(true);
flash('info', 'You have signed out.');
redirect('index.php');
