<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\HomeBanners;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class HomeBannerController extends Controller
{
    public function index(HomeBanners $banners): JsonResponse
    {
        return response()->json(['data' => $banners->presentation(activeOnly: true)])->header('Cache-Control', 'private, no-store');
    }

    public function image(string $id, HomeBanners $banners): BinaryFileResponse
    {
        $path = $banners->imagePath($id);
        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'image/webp', 'Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function store(Request $request, HomeBanners $banners): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        if ($request->has('items_json')) {
            $request->merge(['items' => json_decode((string) $request->input('items_json'), true)]);
        }
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'items' => ['present', 'array', 'list', 'max:10'],
            'items.*.id' => ['required', 'string', 'max:80', 'distinct'],
            'items.*.title' => ['required', 'string', 'max:100'],
            'items.*.active' => ['required', 'boolean'],
            'images' => ['sometimes', 'array', 'list', 'max:10'],
            'images.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=600,min_height=200,max_width=4096,max_height=2048'],
        ]);
        $banners->save($request->user(), (bool) $data['enabled'], $data['items'], $request->file('images', []));

        return back()->with('success', 'Pengaturan banner beranda berhasil disimpan.');
    }
}
