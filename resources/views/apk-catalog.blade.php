<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#087d81">
    <title>Unduh SEMAR · BKK Jateng</title>
    <link rel="icon" href="{{ asset('images/semar-emblem.svg') }}" type="image/svg+xml">
    @include('apk-catalog-styles')
</head>
<body class="catalog">
    <header class="catalog-header">
        <div class="catalog-header-inner">
            <img src="{{ asset('images/semar-logo.svg') }}" alt="SEMAR" width="118" height="32" class="catalog-logo">
            @if ($unlocked)
                <form method="POST" action="{{ route('apk.lock') }}">
                    @csrf
                    <button class="catalog-button catalog-button-outline">Kunci halaman</button>
                </form>
            @endif
        </div>
    </header>
    <main class="catalog-main">
        @if (! $unlocked)
            <section class="catalog-login">
                <img src="{{ asset('absen/icons/SEMAR-192.png') }}" alt="" width="64" height="64" class="catalog-login-icon">
                <h1 class="catalog-login-title">Unduh aplikasi SEMAR</h1>
                <p class="catalog-login-intro">Masukkan kata sandi unduhan untuk melihat rilis Android BKK Jateng.</p>
                <form class="catalog-login-form" method="POST" action="{{ route('apk.unlock') }}">
                    @csrf
                    <label for="password" class="catalog-label">Kata sandi unduhan</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required maxlength="72"
                        @error('password') aria-invalid="true" aria-describedby="password-message" @enderror
                        class="catalog-input">
                    @error('password') <p id="password-message" class="catalog-error" role="alert">{{ $message }}</p> @enderror
                    <button class="catalog-button catalog-button-primary catalog-button-full">Buka halaman unduhan</button>
                </form>
            </section>
        @else
            <section aria-labelledby="app-name">
                <div class="catalog-hero">
                    <img src="{{ asset('absen/icons/SEMAR-192.png') }}" alt="" width="92" height="92" class="catalog-icon">
                    <div class="catalog-app">
                        <h1 id="app-name" class="catalog-title">SEMAR</h1>
                        <p class="catalog-subtitle">Sistem Kehadiran Pegawai BKK Jateng</p>
                        @if ($latest)
                            <div class="catalog-actions">
                                <a href="{{ route('apk.download', $latest->id) }}" class="catalog-button catalog-button-primary">Unduh APK</a>
                                <small class="catalog-version">v{{ $latest->version }} · {{ number_format($latest->size / 1048576, 1, ',', '.') }} MB</small>
                            </div>
                        @else
                            <p class="catalog-unavailable">Belum ada APK yang tersedia.</p>
                        @endif
                    </div>
                </div>
                <dl class="catalog-stats">
                    <div class="catalog-stat">
                        <dt class="catalog-stat-label">Pengguna aktif</dt>
                        <dd class="catalog-stat-value" data-stat="android-users">{{ number_format($activeAndroidUsers, 0, ',', '.') }}</dd>
                    </div>
                    <div class="catalog-stat">
                        <dt class="catalog-stat-label">Total unduhan</dt>
                        <dd class="catalog-stat-value" data-stat="downloads">{{ number_format($downloads, 0, ',', '.') }}</dd>
                    </div>
                    <div class="catalog-stat">
                        <dt class="catalog-stat-label">Platform</dt>
                        <dd class="catalog-stat-value">Android</dd>
                    </div>
                </dl>
            </section>
            <section class="catalog-previews" aria-labelledby="previews">
                <h2 id="previews" class="catalog-heading">Pratinjau</h2>
                <ul aria-label="Tangkapan layar SEMAR" tabindex="0" class="catalog-gallery">
                    @foreach (['beranda' => 'Beranda', 'riwayat' => 'Riwayat kehadiran', 'pengajuan' => 'Pengajuan'] as $screen => $label)
                        <li class="catalog-shot">
                            <figure>
                                <a href="{{ asset('images/semar-previews/'.$screen.'.png') }}" aria-label="Perbesar tangkapan layar {{ $label }}" class="catalog-shot-link">
                                    <img src="{{ asset('images/semar-previews/'.$screen.'.png') }}" width="390" height="844" alt="Tampilan {{ $label }} di aplikasi SEMAR dengan data demo" class="catalog-shot-image" decoding="async" @unless ($loop->first) loading="lazy" @endunless>
                                </a>
                                <figcaption class="catalog-shot-caption">{{ $label }}</figcaption>
                            </figure>
                        </li>
                    @endforeach
                </ul>
                <p class="catalog-shot-note">Tangkapan layar menggunakan data demo.</p>
            </section>
            <section class="catalog-about" aria-labelledby="about">
                <h2 id="about" class="catalog-heading">Tentang SEMAR</h2>
                <p class="catalog-description">Catat jam masuk dan pulang, periksa jadwal kerja, serta ajukan cuti, izin, atau sakit.</p>
            </section>
            <section class="catalog-versions" aria-labelledby="versions">
                <h2 id="versions" class="catalog-heading">Riwayat versi</h2>
                <div class="catalog-release-list">
                    @forelse ($releases as $release)
                        <article class="catalog-release">
                            <div class="catalog-release-top">
                                <div>
                                    <h3 class="catalog-release-title">
                                        Versi {{ $release->version }}
                                        @if ($releases->onFirstPage() && $loop->first)
                                            <span class="catalog-latest">Terbaru</span>
                                        @endif
                                    </h3>
                                    <p class="catalog-release-meta">Build {{ $release->build_number }} · {{ number_format($release->size / 1048576, 1, ',', '.') }} MB · {{ number_format($release->downloads, 0, ',', '.') }} unduhan</p>
                                    <p class="catalog-release-date">{{ \Illuminate\Support\Carbon::parse($release->created_at)->timezone('Asia/Jakarta')->locale('id')->isoFormat('D MMMM YYYY, HH.mm') }} WIB</p>
                                </div>
                                <a href="{{ route('apk.download', $release->id) }}" class="catalog-button catalog-button-outline">Unduh APK</a>
                            </div>
                            <h4 class="catalog-release-notes-title">Catatan pembaruan</h4>
                            <p class="catalog-release-notes">{{ $release->notes ?: 'Belum ada catatan pembaruan.' }}</p>
                        </article>
                    @empty
                        <p class="catalog-empty">Belum ada APK yang tersedia untuk diunduh.</p>
                    @endforelse
                </div>
                @if ($releases->hasPages())
                    <nav aria-label="Halaman riwayat versi" class="catalog-pagination">
                        <span>@if ($releases->previousPageUrl()) <a href="{{ $releases->previousPageUrl() }}">← Sebelumnya</a> @endif</span>
                        <span class="catalog-pagination-current">Halaman {{ $releases->currentPage() }} dari {{ $releases->lastPage() }}</span>
                        <span>@if ($releases->nextPageUrl()) <a href="{{ $releases->nextPageUrl() }}">Berikutnya →</a> @endif</span>
                    </nav>
                @endif
            </section>
            <footer class="catalog-footer">
                Buka file APK setelah unduhan selesai dan ikuti petunjuk instalasi Android. Total unduhan dihitung dari permintaan unduh melalui katalog ini.
            </footer>
        @endif
    </main>
</body>
</html>
