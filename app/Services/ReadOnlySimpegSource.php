<?php

namespace App\Services;

use PDO;
use RuntimeException;

class ReadOnlySimpegSource
{
    public function fetch(): array
    {
        $config = config('hadir.simpeg_db');
        if (! preg_match('/^[a-zA-Z0-9_.:-]+$/', $config['host']) || ! preg_match('/^[a-zA-Z0-9_]+$/', $config['database']) || ! preg_match('/^[a-zA-Z0-9_]+$/', $config['nip_column']) || $config['port'] < 1 || $config['port'] > 65535 || ! $config['username']) {
            throw new RuntimeException('Konfigurasi SIMPEG MySQL tidak lengkap/tidak valid.');
        }
        $pdo = new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'].';charset=utf8mb4', $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5]);
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $pdo->beginTransaction();
        try {
            $nipColumn = $config['nip_column'];
            $columns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tb_pegawai'")->fetchAll(PDO::FETCH_COLUMN);
            $profileSelect = '';
            foreach (['email' => 'email', 'telp' => 'phone', 'tgl_lhr' => 'birth_date'] as $column => $field) {
                if (in_array($column, $columns, true)) {
                    $profileSelect .= ", p.`{$column}` AS `{$field}`";
                }
            }
            foreach (['jenis_kelamin', 'jk', 'gender'] as $column) {
                if (in_array($column, $columns, true)) {
                    $profileSelect .= ", p.`{$column}` AS gender";
                    break;
                }
            }
            $query = $pdo->query("SELECT CAST(j.id_peg AS CHAR) AS id, CAST(p.`{$nipColumn}` AS CHAR) AS nip, p.nama AS nama, mj.kode_jabatan AS master_job_code, mj.nama_jabatan AS jabatan, mj.nama_unit_kerja AS work_unit, mj.level AS job_level, mj.group_jabatan AS job_group, CAST(k.kode_kantor_detail AS CHAR) AS kode_kantor_detail{$profileSelect} FROM tb_jabatan j LEFT JOIN tb_pegawai p ON j.id_peg=p.id_peg LEFT JOIN tb_master_jabatan mj ON CAST(j.kode_jabatan AS CHAR)=CAST(mj.kode_jabatan AS CHAR) LEFT JOIN tb_kantor k ON CAST(j.unit_kerja AS CHAR)=CAST(k.kode_kantor_detail AS CHAR) WHERE j.status_jab='Aktif' ORDER BY j.id_peg LIMIT 10001");
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > 10000 || ! $rows) {
                throw new RuntimeException('Roster kosong atau melebihi batas 10.000 pegawai.');
            }

            return array_map(function (array $row): array {
                if ($row['master_job_code'] === null || $row['nama'] === null) {
                    throw new RuntimeException('Daftar pegawai aktif SIMPEG memiliki referensi pegawai atau jabatan yang tidak lengkap.');
                }
                unset($row['master_job_code']);
                $code = trim((string) $row['kode_kantor_detail']);
                if (! preg_match('/^\d{1,6}$/', $code)) {
                    throw new RuntimeException('Kode kantor SIMPEG tidak valid.');
                }

                return [...$row, 'nip' => trim((string) $row['nip']), 'kode_kantor_detail' => str_pad($code, 6, '0', STR_PAD_LEFT), 'aktif' => true];
            }, $rows);
        } finally {
            $pdo->rollBack();
        }
    }
}
