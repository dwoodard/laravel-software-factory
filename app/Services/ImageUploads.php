<?php

namespace App\Services;

use App\Models\FactoryInstance;
use App\Operations\OperationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pictures attached to a message. They are kept on the private disk, one folder per factory, under random names, and
 * are only ever served through a route that checks the person can see the factory. Only plain raster pictures are
 * accepted: SVG is refused because it can carry script, and the type is read from the file itself, never from its name.
 */
final class ImageUploads
{
    public const MAX_COUNT = 4;

    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_SIDE = 8000;

    /** @var array<string, string> */
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /** A stored name: a random id and one of the allowed extensions. Nothing else is ever served. */
    public const NAME = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(png|jpg|gif|webp)$/';

    public static function directory(FactoryInstance $factory): string
    {
        return "factory/images/{$factory->id}";
    }

    public static function absoluteDirectory(FactoryInstance $factory): string
    {
        return Storage::disk('local')->path(self::directory($factory));
    }

    public static function mimeFor(string $name): ?string
    {
        return array_search(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::TYPES, true) ?: null;
    }

    /**
     * Check a picture and keep it.
     *
     * @return string the path on the private disk
     */
    public function store(FactoryInstance $factory, UploadedFile $file): string
    {
        $real = (string) $file->getRealPath();

        if (! $file->isValid() || filesize($real) > self::MAX_BYTES) {
            throw new OperationException('invalid', 'A picture can be at most '.(self::MAX_BYTES / 1024 / 1024).' MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($real);
        $size = $mime && isset(self::TYPES[$mime]) ? @getimagesize($real) : false;

        if ($size === false) {
            throw new OperationException('invalid', 'Only PNG, JPEG, GIF and WebP pictures can be attached.');
        }
        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            throw new OperationException('invalid', 'A picture can be at most '.self::MAX_SIDE.' pixels on a side.');
        }

        $name = Str::uuid()->toString().'.'.self::TYPES[$mime];
        Storage::disk('local')->putFileAs(self::directory($factory), $file, $name);

        return self::directory($factory).'/'.$name;
    }

    public static function absolute(string $relative): string
    {
        return Storage::disk('local')->path($relative);
    }

    /** @param  list<string>  $paths */
    public static function forget(array $paths): void
    {
        Storage::disk('local')->delete($paths);
    }
}
