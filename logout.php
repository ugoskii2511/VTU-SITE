<?php
require_once __DIR__ . '/config.php';

session_unset();
session_destroy();

// Restart a clean session to carry the flash message
session_start();
$_SESSION['flash'] = ['type' => 'success', 'msg' => 'You have been signed out successfully.'];

redirect(SITE_URL . '/login.php');
