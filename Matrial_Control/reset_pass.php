<?php
require 'koneksi.php';

$password_baru = 'admin123';
$hash_valid = password_hash($password_baru, PASSWORD_DEFAULT);

try {
    // 1. Perlebar kolom password agar hash tidak terpotong
    $pdo->exec("ALTER TABLE users MODIFY password VARCHAR(255) NOT NULL");

    // 2. Update password untuk akun admin
    $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE username = 'gudang_probo'");
    $stmt->execute([$hash_valid]);

    echo "<h2>SUKSES!</h2>";
    echo "Password untuk user <b>admin</b> telah direset menjadi: <b>admin123</b><br>";
    echo "Hash yang tersimpan: <code>$hash_valid</code><br><br>";
    echo "<a href='login.php'>Silakan klik di sini untuk Login kembali</a>";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>