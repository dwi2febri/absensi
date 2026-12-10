<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#087d81">
    <title>Unduh SEMAR · BKK Jateng</title>
    <link rel="icon" href="{{ asset('images/semar-emblem.svg') }}" type="image/svg+xml">
    @vite('resources/css/apk-catalog.css')
</head>
<body class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased">
    <header class="border-b border-slate-200 bg-white">
        <div class="mx-auto flex max-w-5xl items-center justify-between gap-4 px-5 py-4 sm:px-8">
            <img src="{{ asset('images/semar-logo.svg') }}" alt="SEMAR" class="h-10 max-w-40 object-contain object-left">
            @if ($unlocked)
                <form method="POST" action="{{ route('apk.lock') }}">
                    @csrf
                    <button class="rounded-full border border-slate-200 px-4 py-2 text-sm font-semibold hover:bg-slate-100">Kunci halaman</button>
                </form>
            @endif
        </div>
    </header>
    <main class="mx-auto max-w-5xl px-5 py-10 sm:px-8 sm:py-16">
        @if (! $unlocked)
            <section class="mx-auto max-w-md rounded-3xl border border-slate-200 bg-white p-7 shadow-sm sm:p-9">
                <img src="{{ asset('absen/icons/SEMAR-192.png') }}" alt="" class="mb-6 size-16 rounded-2xl">
                <h1 class="text-3xl font-bold tracking-tight">Unduh aplikasi SEMAR</h1>
                <p class="mt-3 text-sm leading-relaxed text-slate-600">Masukkan kata sandi unduhan untuk melihat rilis Android BKK Jateng.</p>
                <form class="mt-7 space-y-4" method="POST" action="{{ route('apk.unlock') }}">
                    @csrf
                    <label for="password" class="block text-sm font-semibold">Kata sandi unduhan</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required maxlength="72"
                        @error('password') aria-invalid="true" aria-describedby="password-message" @enderror
                        class="w-full rounded-xl border border-slate-300 px-4 py-3 focus:border-teal-700 focus:outline-2 focus:outline-teal-700">
                    @error('password') <p id="password-message" class="text-sm text-red-700" role="alert">{{ $message }}</p> @enderror
                    <button class="w-full rounded-full bg-teal-700 px-5 py-3 font-semibold text-white hover:bg-teal-800">Buka halaman unduhan</button>
                </form>
            </section>
        @else
            <section class="overflow-hidden rounded-3xl border border-slate-200 bg-white shadow-sm">
                <div class="grid gap-6 p-5 sm:p-9 lg:grid-cols-[1.65fr_1fr] lg:items-center lg:gap-10">
                    <div>
                        <div class="flex items-center gap-4 sm:gap-6">
                            <img src="{{ asset('absen/icons/SEMAR-192.png') }}" alt="" class="size-20 shrink-0 rounded-[22%] shadow-md sm:size-28">
                            <div>
                                <h1 class="text-4xl font-bold tracking-tight sm:text-5xl">SEMAR</h1>
                                <p class="mt-1.5 text-sm font-bold text-teal-800 sm:text-base">BKK Jateng</p>
                                <p class="mt-1 text-sm text-slate-600">Sistem Kehadiran Pegawai</p>
                            </div>
                        </div>
                        <dl class="mt-7 grid grid-cols-3 divide-x divide-slate-200 rounded-2xl bg-slate-50 py-4 text-center">
                            <div class="flex flex-col-reverse gap-1 px-1">
                                <dt class="text-xs text-slate-600">Pengguna aktif</dt>
                                <dd class="font-bold tabular-nums" data-stat="android-users">{{ number_format($activeAndroidUsers, 0, ',', '.') }}</dd>
                            </div>
                            <div class="flex flex-col-reverse gap-1 px-1">
                                <dt class="text-xs text-slate-600">Total unduhan</dt>
                                <dd class="font-bold tabular-nums" data-stat="downloads">{{ number_format($downloads, 0, ',', '.') }}</dd>
                            </div>
                            <div class="flex flex-col-reverse gap-1 px-1">
                                <dt class="text-xs text-slate-600">Platform</dt>
                                <dd class="font-bold">Android</dd>
                            </div>
                        </dl>
                    </div>
                    <div class="border-t border-slate-200 pt-5 lg:border-t-0 lg:border-l lg:pt-0 lg:pl-10">
                        @if ($latest)
                            <a href="{{ route('apk.download', $latest->id) }}" class="block rounded-xl bg-teal-700 px-5 py-3.5 text-center font-semibold text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-3 focus-visible:outline-teal-700">
                                Unduh APK
                            </a>
                            <p class="mt-3 text-center text-sm text-slate-600">Versi {{ $latest->version }} · Build {{ $latest->build_number }} · {{ number_format($latest->size / 1048576, 1, ',', '.') }} MB</p>
                        @else
                            <p class="rounded-xl bg-slate-100 p-4 text-center text-sm text-slate-600">Belum ada APK yang tersedia.</p>
                        @endif
                    </div>
                </div>
            </section>
            <section class="mt-8" aria-labelledby="about">
                <h2 id="about" class="text-2xl font-bold tracking-tight">Tentang aplikasi</h2>
                <p class="mt-2 max-w-2xl leading-relaxed text-slate-600">Catat kehadiran, lihat jadwal kerja, dan pantau pengajuan pegawai dari satu aplikasi.</p>
                <ul class="mt-5 grid gap-3 sm:grid-cols-3">
                    <li class="rounded-2xl border border-slate-200 bg-white p-4">
                        <h3 class="font-semibold text-teal-800">Kehadiran</h3>
                        <p class="mt-1 text-sm text-slate-600">Clock In, Clock Out, dan riwayat absensi.</p>
                    </li>
                    <li class="rounded-2xl border border-slate-200 bg-white p-4">
                        <h3 class="font-semibold text-teal-800">Jadwal kerja</h3>
                        <p class="mt-1 text-sm text-slate-600">Lihat jam kerja harian dan kalender libur.</p>
                    </li>
                    <li class="rounded-2xl border border-slate-200 bg-white p-4">
                        <h3 class="font-semibold text-teal-800">Pengajuan</h3>
                        <p class="mt-1 text-sm text-slate-600">Ajukan cuti, izin, atau sakit dan cek statusnya.</p>
                    </li>
                </ul>
            </section>
            <section class="mt-9" aria-labelledby="versions">
                <h2 id="versions" class="mb-4 text-2xl font-bold tracking-tight">Riwayat versi</h2>
                <div class="space-y-3">
                    @forelse ($releases as $release)
                        <article class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
                            <div class="flex flex-wrap items-start justify-between gap-4">
                                <div>
                                    <h3 class="text-lg font-bold">
                                        Versi {{ $release->version }}
                                        @if ($releases->onFirstPage() && $loop->first)
                                            <span class="ml-2 rounded-full bg-teal-50 px-3 py-1 text-xs text-teal-800">Terbaru</span>
                                        @endif
                                    </h3>
                                    <p class="mt-2 text-sm text-slate-600">Build {{ $release->build_number }} · {{ number_format($release->size / 1048576, 1, ',', '.') }} MB · {{ number_format($release->downloads, 0, ',', '.') }} unduhan</p>
                                    <p class="mt-1 text-sm text-slate-600">{{ \Illuminate\Support\Carbon::parse($release->created_at)->timezone('Asia/Jakarta')->locale('id')->isoFormat('D MMMM YYYY, HH.mm') }} WIB</p>
                                </div>
                                <a href="{{ route('apk.download', $release->id) }}" class="rounded-full border border-teal-700 px-4 py-2 text-sm font-semibold text-teal-800 hover:bg-teal-50">Unduh APK</a>
                            </div>
                            <h4 class="mt-5 text-sm font-semibold">Catatan pembaruan</h4>
                            <p class="mt-1 whitespace-pre-wrap wrap-anywhere text-sm leading-relaxed text-slate-600">{{ $release->notes ?: 'Belum ada catatan pembaruan.' }}</p>
                        </article>
                    @empty
                        <p class="rounded-2xl border border-slate-200 bg-white p-6 text-slate-600">Belum ada APK yang tersedia untuk diunduh.</p>
                    @endforelse
                </div>
                @if ($releases->hasPages())
                    <nav aria-label="Halaman riwayat versi" class="mt-6 flex items-center justify-between gap-4 text-sm font-semibold text-teal-800">
                        <span>@if ($releases->previousPageUrl()) <a href="{{ $releases->previousPageUrl() }}">← Sebelumnya</a> @endif</span>
                        <span class="text-slate-600">Halaman {{ $releases->currentPage() }} dari {{ $releases->lastPage() }}</span>
                        <span>@if ($releases->nextPageUrl()) <a href="{{ $releases->nextPageUrl() }}">Berikutnya →</a> @endif</span>
                    </nav>
                @endif
            </section>
            <footer class="mt-8 border-t border-slate-200 pt-5 text-sm leading-relaxed text-slate-600">
                Buka file APK setelah unduhan selesai dan ikuti petunjuk instalasi Android. Total unduhan dihitung dari permintaan unduh melalui katalog ini.
            </footer>
        @endif
    </main>
</body>
</html>
