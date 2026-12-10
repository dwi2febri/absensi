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
<body class="min-h-screen bg-[#f3f7f7] font-sans text-slate-900 antialiased">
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
            <section class="rounded-3xl border border-teal-100 bg-linear-to-br from-white to-teal-50 p-6 sm:p-10">
                <div class="flex flex-wrap items-center gap-5 sm:gap-7">
                    <img src="{{ asset('absen/icons/SEMAR-192.png') }}" alt="" class="size-20 rounded-3xl shadow-sm sm:size-28">
                    <div>
                        <h1 class="text-4xl font-bold tracking-tight sm:text-5xl">SEMAR</h1>
                        <p class="mt-2 font-semibold text-teal-800">BKK Jateng</p>
                        <p class="mt-1 text-sm text-slate-600">Sistem Kehadiran Pegawai · Android</p>
                    </div>
                </div>
                <p class="mt-6 max-w-xl leading-relaxed text-slate-700">Catat kehadiran, lihat jadwal kerja, dan pantau pengajuan pegawai dari satu aplikasi.</p>
                @if ($releases->onFirstPage() && ($latest = $releases->first()))
                    <a href="{{ route('apk.download', $latest->id) }}" class="mt-6 inline-block rounded-full bg-teal-700 px-6 py-3 font-semibold text-white hover:bg-teal-800">
                        Unduh versi {{ $latest->version }} · {{ number_format($latest->size / 1048576, 1, ',', '.') }} MB
                    </a>
                    <p class="mt-3 text-sm text-slate-600">Setelah unduhan selesai, buka file APK dan ikuti langkah instalasi Android.</p>
                @endif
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
                                    <p class="mt-2 text-sm text-slate-600">Build {{ $release->build_number }} · {{ number_format($release->size / 1048576, 1, ',', '.') }} MB · {{ \Illuminate\Support\Carbon::parse($release->created_at)->timezone('Asia/Jakarta')->locale('id')->isoFormat('D MMMM YYYY, HH.mm') }} WIB</p>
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
        @endif
    </main>
</body>
</html>