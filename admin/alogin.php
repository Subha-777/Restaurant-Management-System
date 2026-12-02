<?php
session_start();
if (!empty($_SESSION['admin_logged_in'])) {
    header('Location: home.php');
    exit();
}
header('Location: ../user/login.php');
exit();