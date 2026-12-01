<?php
$host = 'sql302.infinityfree.com';
$dbname = 'if0_43441630_material_control';
$username = 'if0_43441630';
$password = 'ilol1208';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die("Koneksi gagal: " . $e->getMessage());
}
?>