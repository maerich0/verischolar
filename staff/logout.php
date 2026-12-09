<?php
require_once __DIR__ . '/../config/config.php';

unset($_SESSION['staff_id'], $_SESSION['staff_name']);
session_regenerate_id(true);
redirect('index.php');
