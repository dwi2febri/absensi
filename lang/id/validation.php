<?php

return [
    'required' => 'Kolom :attribute wajib diisi.', 'required_if' => 'Kolom :attribute wajib diisi.',
    'email' => 'Format :attribute tidak valid.', 'unique' => ':attribute sudah digunakan.', 'exists' => ':attribute tidak ditemukan.',
    'date' => 'Format tanggal :attribute tidak valid.', 'date_format' => 'Format :attribute harus :format.',
    'after' => 'Kolom :attribute harus setelah :date.', 'after_or_equal' => 'Kolom :attribute harus pada atau setelah :date.',
    'before_or_equal' => 'Kolom :attribute harus pada atau sebelum :date.', 'boolean' => 'Kolom :attribute harus berupa ya/tidak.',
    'integer' => 'Kolom :attribute harus bilangan bulat.', 'numeric' => 'Kolom :attribute harus berupa angka.',
    'string' => 'Kolom :attribute harus berupa teks.', 'array' => 'Kolom :attribute harus berupa daftar.',
    'in' => 'Pilihan :attribute tidak valid.', 'distinct' => 'Kolom :attribute tidak boleh duplikat.',
    'digits' => 'Kolom :attribute harus :digits digit.', 'uuid' => 'Format :attribute tidak valid.', 'file' => 'Kolom :attribute harus berupa berkas.',
    'mimes' => 'Format :attribute harus salah satu dari: :values.', 'present' => 'Kolom :attribute harus disertakan.',
    'different' => 'Kolom :attribute harus berbeda dari :other.',
    'min' => ['string' => ':attribute minimal :min karakter.', 'numeric' => ':attribute minimal :min.', 'array' => ':attribute minimal :min item.', 'file' => ':attribute minimal :min KB.'],
    'max' => ['string' => ':attribute maksimal :max karakter.', 'numeric' => ':attribute maksimal :max.', 'array' => ':attribute maksimal :max item.', 'file' => ':attribute maksimal :max KB.'],
    'between' => ['numeric' => ':attribute harus antara :min dan :max.', 'string' => ':attribute harus antara :min dan :max karakter.'],
    'attributes' => ['name' => 'nama', 'email' => 'email', 'password' => 'kata sandi', 'office_id' => 'kantor', 'employee_id' => 'pegawai', 'location_ids' => 'lokasi', 'latitude' => 'latitude', 'longitude' => 'longitude', 'radius_m' => 'radius', 'reason' => 'alasan', 'from' => 'tanggal awal', 'to' => 'tanggal akhir', 'start_date' => 'tanggal mulai', 'end_date' => 'tanggal selesai'],
];
