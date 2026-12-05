<?php
session_start();
header('Content-Type: text/plain');
var_dump($_SESSION['user_id'] ?? null, $_SESSION['role'] ?? null, $_SESSION['staff_type'] ?? null);
