<?php

namespace App\Http\Controllers\Factories;

use App\Http\Controllers\Controller;
use App\Models\FactoryInstance;
use App\Services\ImageUploads;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Serves a picture attached to a message, to people who can see the factory. Nothing is public. */
class ImageController extends Controller
{
    public function show(FactoryInstance $factory, string $image): BinaryFileResponse
    {
        Gate::authorize('view', $factory);
        abort_unless(preg_match(ImageUploads::NAME, $image) === 1, 404);

        $path = ImageUploads::absoluteDirectory($factory).'/'.$image;
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => ImageUploads::mimeFor($image),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
