<?php

namespace Offline;

use App\Pilot\Retail;
use PDO;
use RuntimeException;

// Offline only. Never include this directory in the web release.
final class Provision
{
    public static function seed(PDO $db, string $dir): array
    {
        if (PHP_SAPI !== 'cli' || realpath($dir) !== $dir || (fileperms($dir) & 0777) !== 0700
            || (int) $db->query('SELECT @@skip_networking')->fetchColumn() !== 1
            || (int) $db->query("SELECT COUNT(*) FROM mysql.global_priv WHERE User='PUBLIC' AND JSON_VALUE(Priv,'$.access')<>0")->fetchColumn() !== 0) {
            throw new RuntimeException;
        }
        $profiles = [];
        foreach (Retail::SHOPS as $shop => $id) {
            $name = 'obi_lab_'.$shop;
            $db->exec("CREATE DATABASE $name");
            $db->exec("CREATE TABLE $name.receipts (id INT PRIMARY KEY,period_code VARCHAR(7) NOT NULL,state VARCHAR(16) NOT NULL,paid_on DATE NULL) ENGINE=InnoDB");
            $db->exec("CREATE TABLE $name.items (id INT PRIMARY KEY,receipt_id INT NOT NULL,category VARCHAR(24) NOT NULL,net_clp DECIMAL(18,0) NOT NULL, FOREIGN KEY(receipt_id) REFERENCES $name.receipts(id)) ENGINE=InnoDB");
            $password = bin2hex(random_bytes(32));
            $db->exec("CREATE USER '$name'@'localhost' IDENTIFIED BY '$password'");
            foreach (Retail::rows($shop) as $table => $rows) {
                $insert = $db->prepare("INSERT INTO $name.$table VALUES (?,?,?,?)");
                foreach ($rows as $row) {
                    $insert->execute($row);
                }
                $fields = implode(',', Retail::COLUMNS[$table]);
                $db->exec("GRANT SELECT ($fields) ON $name.$table TO '$name'@'localhost'");
            }
            $raw = json_encode($password, JSON_THROW_ON_ERROR);
            self::write("$dir/$name.json", $raw);
            $profiles[$id] = ['schema' => $name, 'user' => $name, 'credential_ref' => $name, 'digest' => hash('sha256', $raw), 'columns' => Retail::COLUMNS];
        }
        self::write("$dir/profiles.json", json_encode($profiles, JSON_THROW_ON_ERROR));
        self::write("$dir/retail.json", Retail::document());

        return $profiles;
    }

    private static function write(string $file, string $data): void
    {
        $old = umask(0077);
        try {
            $handle = fopen($file, 'xb');
            if (! $handle || fwrite($handle, $data) !== strlen($data) || ! fclose($handle)) {
                throw new RuntimeException;
            }
        } finally {
            umask($old);
        }
    }
}
