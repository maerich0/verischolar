<?php
require_once __DIR__ . '/../config/config.php';

unset($_SESSION['student_id'], $_SESSION['after_login']);
session_regenerate_id(true);
flash('success', 'You have been logged out.');
redirect('student/home.php');
