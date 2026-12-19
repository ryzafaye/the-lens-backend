<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ArticleImageService
{
    public const COVER_MAX_MB = 30;
    public const COVER_MAX_KB = self::COVER_MAX_MB * 1024;

    protected ?ImageUploadService $imageUploadService;

    public static function coverValidationRule(): string
    {
        return 'nullable|image|mimes:jpeg,png,jpg,webp|max:' . self::COVER_MAX_KB;
    }

    /**
     * @return array<string, string>
     */
    public static function coverValidationMessages(): array
    {
        return [
            'cover_image.image' => 'The cover photo must be a valid image file.',
            'cover_image.mimes' => 'The cover photo must be a JPG, PNG, or WEBP image.',
            'cover_image.max' => 'The image must not exceed ' . self::COVER_MAX_MB . 'MB.',
        ];
    }

    public function __construct(?ImageUploadService $imageUploadService = null)
    {
        $this->imageUploadService = $imageUploadService;
    }

    protected function resolveImageUploadService(): ?ImageUploadService
    {
        if ($this->imageUploadService !== null) {
            return $this->imageUploadService;
        }

        try {
            return app(ImageUploadService::class);
        } catch (\Throwable $e) {
            Log::warning('Cloudinary service unavailable, using local storage fallback: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Upload a file/data URI to Cloudinary or local storage fallback.
     * Logs structured errors clearly if Cloudinary rejects an upload (e.g. a direct API client
     * sending a raw >10MB file that bypassed client-side compression).
     *
     * @return array{file_url: string, public_id: ?string}
     */
    private function uploadAsset(UploadedFile|string $fileOrData, string $imageType = 'photo'): array
    {
        $fileUrl = '';
        $publicId = null;
        $uploadService = $this->resolveImageUploadService();
        $fileSize = $fileOrData instanceof UploadedFile ? (int) ($fileOrData->getSize() ?: 0) : strlen((string) $fileOrData);
        $fileName = $fileOrData instanceof UploadedFile ? $fileOrData->getClientOriginalName() : 'inline-data-uri';
        $exceedsCloudinaryFreeCap = $fileSize > (10 * 1024 * 1024);

        if ($uploadService !== null) {
            try {
                $folder = ImageUploadService::resolveFolder(Str::plural($imageType));
                $uploadRes = $uploadService->uploadImage($fileOrData, $folder);
                if (!empty($uploadRes['secure_url'])) {
                    $fileUrl = (string) $uploadRes['secure_url'];
                    $publicId = !empty($uploadRes['public_id']) ? (string) $uploadRes['public_id'] : null;
                }
            } catch (\Throwable $e) {
                Log::error('Cloudinary article image upload failed; falling back to ephemeral local storage.', [
                    'filename' => $fileName,
                    'size_bytes' => $fileSize,
                    'exceeds_cloudinary_10mb_cap' => $exceedsCloudinaryFreeCap,
                    'image_type' => $imageType,
                    'fallback' => 'ephemeral_local_storage',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (empty($fileUrl)) {
            if ($uploadService === null) {
                Log::warning('Cloudinary unavailable; storing article image in ephemeral local storage.', [
                    'filename' => $fileName,
                    'size_bytes' => $fileSize,
                    'exceeds_cloudinary_10mb_cap' => $exceedsCloudinaryFreeCap,
                    'image_type' => $imageType,
                    'fallback' => 'ephemeral_local_storage',
                ]);
            }
            $fileUrl = $this->resolveFileUrlLocally($fileOrData, $imageType);
        }

        return [
            'file_url' => $fileUrl,
            'public_id' => $publicId,
        ];
    }

    /**
     * Resolve normalized file extension (jpg, png, webp, etc.) for storage in article_images.file_type.
     */
    public static function resolveFileType(UploadedFile|string $fileOrData, ?string $uploadedUrl = null): string
    {
        $ext = '';

        if ($fileOrData instanceof UploadedFile) {
            $ext = strtolower((string) ($fileOrData->getClientOriginalExtension() ?: $fileOrData->extension() ?: ''));
            if ($ext === '') {
                $mime = strtolower((string) ($fileOrData->getMimeType() ?: $fileOrData->getClientMimeType() ?: ''));
                $ext = match ($mime) {
                    'image/jpeg', 'image/jpg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    'image/gif' => 'gif',
                    'image/svg+xml' => 'svg',
                    default => '',
                };
            }
        } elseif (is_string($fileOrData) && preg_match('/^data:image\/([a-z0-9.+-]+);base64,/i', $fileOrData, $m)) {
            $ext = strtolower($m[1]);
        }

        if ($ext === '' && !empty($uploadedUrl)) {
            $path = parse_url($uploadedUrl, PHP_URL_PATH);
            if (is_string($path)) {
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            }
        }

        if ($ext === 'jpeg') {
            $ext = 'jpg';
        } elseif ($ext === 'svg+xml') {
            $ext = 'svg';
        }

        return in_array($ext, ['jpg', 'png', 'webp', 'gif', 'svg'], true) ? $ext : 'jpg';
    }

    /**
     * Directly upload and attach a cover image to an article.
     */
    public function storeApprovedCoverForArticle(
        Article $article,
        User $uploader,
        UploadedFile|string $fileOrData,
        ?int $approvedById = null,
        string $status = 'approved',
        ?string $title = null,
        ?string $credit = null
    ): ArticleImage {
        $uploaded = $this->uploadAsset($fileOrData, 'photo');
        $fileType = self::resolveFileType($fileOrData, $uploaded['file_url']);

        ArticleImage::where('article_id', $article->id)
            ->where('is_cover', true)
            ->update(['is_cover' => false]);

        $cleanTitle = trim((string) ($title ?? ''));
        if ($cleanTitle === '' && $fileOrData instanceof UploadedFile) {
            $base = pathinfo($fileOrData->getClientOriginalName(), PATHINFO_FILENAME);
            $cleanTitle = trim((string) $base);
        }

        $cleanCredit = trim((string) ($credit ?? ''));

        return ArticleImage::create([
            'article_id' => $article->id,
            'uploader_id' => $uploader->id,
            'approved_by' => $approvedById,
            'title' => $cleanTitle !== '' ? $cleanTitle : ($article->title ?: 'Article Cover'),
            'credit' => $cleanCredit !== '' ? $cleanCredit : null,
            'file_type' => $fileType,
            'file_url' => $uploaded['file_url'],
            'public_id' => $uploaded['public_id'],
            'is_cover' => true,
        ]);
    }

    /**
     * Update credit/uploader or title on the active cover image without re-uploading the file.
     */
    public function updateCoverMetadata(
        Article $article,
        ?int $uploaderId = null,
        ?string $title = null,
        ?string $credit = null,
        bool $updateCredit = false
    ): void {
        $cover = ArticleImage::where('article_id', $article->id)
            ->where('is_cover', true)
            ->latest('id')
            ->first();

        if (!$cover) {
            return;
        }

        $dirty = false;
        if ($uploaderId !== null && $uploaderId > 0 && (int) $cover->uploader_id !== $uploaderId) {
            $cover->uploader_id = $uploaderId;
            $dirty = true;
        }
        if ($title !== null) {
            $cleanTitle = trim($title);
            if ($cleanTitle !== '' && $cover->title !== $cleanTitle) {
                $cover->title = $cleanTitle;
                $dirty = true;
            }
        }
        if ($updateCredit) {
            $cleanCredit = trim((string) ($credit ?? ''));
            $nextCredit = $cleanCredit !== '' ? $cleanCredit : null;
            if ($cover->credit !== $nextCredit) {
                $cover->credit = $nextCredit;
                $dirty = true;
            }
        }

        if ($dirty) {
            $cover->save();
        }
    }

    /**
     * Permanently delete an editorial cover image from Cloudinary/local storage and database.
     */
    public function permanentlyDeleteImage(ArticleImage $image): bool
    {
        $uploadService = $this->resolveImageUploadService();
        if (
            $uploadService !== null &&
            (!empty($image->public_id) || str_contains((string) $image->file_url, 'res.cloudinary.com'))
        ) {
            try {
                $uploadService->deleteImage($image->public_id, $image->file_url);
            } catch (\Throwable $e) {
                Log::warning('Cloudinary permanent delete warning: ' . $e->getMessage());
            }
        }

        $urlPath = parse_url((string) $image->file_url, PHP_URL_PATH);
        if (is_string($urlPath) && str_contains($urlPath, '/uploads/')) {
            $relative = ltrim(substr($urlPath, strpos($urlPath, '/uploads/') + 1), '/');
            $publicCandidate = public_path($relative);
            if (File::exists($publicCandidate)) {
                @File::delete($publicCandidate);
            }
            if (Storage::disk('public')->exists($relative)) {
                Storage::disk('public')->delete($relative);
            }
        }

        return (bool) $image->delete();
    }

    /**
     * Resolve file upload or data URL to a local accessible asset URL (fallback).
     */
    private function resolveFileUrlLocally(UploadedFile|string $fileOrData, string $imageType): string
    {
        if ($fileOrData instanceof UploadedFile) {
            $folderName = 'uploads/' . Str::plural($imageType);
            $extension = $fileOrData->extension() ?: $fileOrData->getClientOriginalExtension() ?: 'png';
            $fileName = Str::uuid()->toString() . '.' . $extension;

            try {
                $path = Storage::disk('public')->putFileAs($folderName, $fileOrData, $fileName);
                return Storage::disk('public')->url($path);
            } catch (\Throwable) {
                $destinationPath = rtrim(str_replace('/', DIRECTORY_SEPARATOR, public_path($folderName)), DIRECTORY_SEPARATOR);
                if (!File::isDirectory($destinationPath)) {
                    File::makeDirectory($destinationPath, 0777, true, true);
                }
                @copy($fileOrData->getRealPath(), $destinationPath . DIRECTORY_SEPARATOR . $fileName);
                return asset($folderName . '/' . $fileName);
            }
        }

        if (is_string($fileOrData) && str_starts_with($fileOrData, 'data:image/')) {
            $folderName = 'uploads/' . Str::plural($imageType);
            $destinationPath = rtrim(str_replace('/', DIRECTORY_SEPARATOR, public_path($folderName)), DIRECTORY_SEPARATOR);

            if (!File::isDirectory($destinationPath)) {
                File::makeDirectory($destinationPath, 0777, true, true);
            }

            if (preg_match('/^data:image\/(\w+);base64,/', $fileOrData, $matches)) {
                $ext = $matches[1] === 'svg+xml' ? 'svg' : ($matches[1] === 'jpeg' ? 'jpg' : $matches[1]);
                $data = substr($fileOrData, strpos($fileOrData, ',') + 1);
                $decoded = base64_decode($data);
                if ($decoded !== false) {
                    $fileName = Str::uuid()->toString() . '.' . $ext;
                    File::put($destinationPath . '/' . $fileName, $decoded);
                    return asset($folderName . '/' . $fileName);
                }
            }

            return $fileOrData;
        }

        return (string) $fileOrData;
    }
}
