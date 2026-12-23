<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:build-error-pages')]
#[Description('Bangun halaman error statis Nginx dan tampilan offline PWA')]
class BuildErrorPages extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $pages = json_decode(file_get_contents(public_path('errors/messages.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($pages as $code => $page) {
            $code = (string) $code;
            $html = view('errors.semar', compact('code', 'page'))->render();
            file_put_contents(public_path('errors/'.$code.'.html'), $html);
            if ($code === 'offline') {
                $worker = file_get_contents(public_path('pwa-worker.js'));
                $worker = 'const offlinePage = '.json_encode($html, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR).";\n\n".substr($worker, strpos($worker, "self.addEventListener('install'"));
                file_put_contents(public_path('pwa-worker.js'), $worker);
            }
        }
        $this->info('Halaman error dan offline PWA berhasil dibangun.');

        return self::SUCCESS;
    }
}
