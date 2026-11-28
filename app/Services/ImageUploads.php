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
 * An iPhone's HEIC or HEIF photo is turned into a JPEG when it is kept, since browsers and models do not read HEIC. The
 * JPEG is turned the right way up and carries none of the photo's metadata, such as where it was taken.
 */
final class ImageUploads
{
    public const MAX_COUNT = 4;

    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_SIDE = 8000;

    /** @var array<string, string> */
    private const TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    /** @var list<string> */
    private const HEIC = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];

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
        if (in_array($mime, self::HEIC, true)) {
            return $this->storeHeic($factory, $real);
        }
        $size = $mime && isset(self::TYPES[$mime]) ? @getimagesize($real) : false;

        if ($size === false) {
            throw new OperationException('invalid', 'Only PNG, JPEG, GIF, WebP and HEIC pictures can be attached.');
        }
        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            throw new OperationException('invalid', 'A picture can be at most '.self::MAX_SIDE.' pixels on a side.');
        }

        $name = Str::uuid()->toString().'.'.self::TYPES[$mime];
        Storage::disk('local')->putFileAs(self::directory($factory), $file, $name);

        return self::directory($factory).'/'.$name;
    }

    /** An iPhone photo, kept as a JPEG. */
    private function storeHeic(FactoryInstance $factory, string $real): string
    {
        if (! class_exists(\Imagick::class) || \Imagick::queryFormats('HEIC') === []) {
            throw new OperationException('invalid', 'This server cannot read HEIC pictures. Send it as a JPEG or PNG.');
        }

        try {
            $image = new \Imagick;
            $image->pingImage($real);
            if ($image->getImageWidth() > self::MAX_SIDE || $image->getImageHeight() > self::MAX_SIDE) {
                throw new OperationException('invalid', 'A picture can be at most '.self::MAX_SIDE.' pixels on a side.');
            }
            $image->clear();
            $image->readImage($real);
            $image->setIteratorIndex(0);
            $image->autoOrient();
            $image->stripImage();
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(85);
            $jpeg = $image->getImageBlob();
            $image->clear();
        } catch (\ImagickException) {
            throw new OperationException('invalid', 'That HEIC picture could not be read.');
        }

        if (strlen($jpeg) > self::MAX_BYTES) {
            throw new OperationException('invalid', 'A picture can be at most '.(self::MAX_BYTES / 1024 / 1024).' MB.');
        }

        $path = self::directory($factory).'/'.Str::uuid()->toString().'.jpg';
        Storage::disk('local')->put($path, $jpeg);

        return $path;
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
