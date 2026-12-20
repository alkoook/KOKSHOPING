<?php

namespace App\Services;

use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Models\CustomerFeedback;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

class CustomerFeedbackService
{
    /** @var list<string> */
    public const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public const MAX_IMAGE_BYTES = 5242880; // 5 MB

    public const MAX_DIMENSION = 6000;

    public function __construct(
        private AdminNotificationService $notifications,
        private AuditService $audit,
    ) {}

    /**
     * @param  list<TemporaryUploadedFile>  $images
     */
    public function submit(string $type, string $message, ?string $name, ?string $phone, array $images, string $ip, bool $publicationConsent = false): CustomerFeedback
    {
        $feedbackType = FeedbackType::from($type);
        $message = trim($message);

        if ($message === '' || mb_strlen($message) < 5) {
            throw new DomainException('اكتب رأيك أو اقتراحك في خمسة أحرف على الأقل.');
        }

        if (count($images) > 5) {
            throw new DomainException('الحد الأقصى خمس صور لكل إرسال.');
        }

        $hash = hash('sha256', implode('|', [$feedbackType->value, mb_strtolower($message), trim((string) $phone)]));
        if (CustomerFeedback::query()->where('content_hash', $hash)->where('created_at', '>=', now()->subMinutes(10))->exists()) {
            throw new DomainException('استلمنا رأياً مطابقاً قبل قليل؛ شكراً لتعاونك.');
        }

        $feedbackId = null;
        try {
            $feedback = DB::transaction(function () use ($name, $phone, $feedbackType, $message, $hash, $ip, $publicationConsent, $images, &$feedbackId): CustomerFeedback {
                $feedback = CustomerFeedback::query()->create([
                    'name' => $name !== null && trim($name) !== '' ? mb_substr(trim($name), 0, 120) : null,
                    'phone' => $phone !== null && trim($phone) !== '' ? mb_substr(trim($phone), 0, 40) : null,
                    'type' => $feedbackType,
                    'message' => mb_substr($message, 0, 5000),
                    'status' => FeedbackStatus::New,
                    'is_approved' => false,
                    'publication_consent' => $publicationConsent,
                    'content_hash' => $hash,
                    'ip_address' => $ip !== '' ? mb_substr($ip, 0, 45) : null,
                ]);
                $feedbackId = $feedback->id;

                foreach ($images as $image) {
                    $feedback->images()->create($this->storeImage($image, $feedback));
                }

                $this->audit->record('feedback.submitted', $feedback, null, newValues: [
                    'type' => $feedbackType->value,
                    'message_length' => mb_strlen($message),
                    'images' => count($images),
                ], request: request());

                return $feedback;
            });
        } catch (Throwable $exception) {
            if ($feedbackId !== null) {
                Storage::disk('local')->deleteDirectory("feedback/{$feedbackId}");
            }

            throw $exception;
        }

        $this->notifications->publish(
            "feedback.received:{$feedback->id}",
            'feedback',
            'رأي جديد من عميل',
            ($feedback->publicName()).' — '.$feedbackType->label(),
            'admin.feedback.index',
            $feedback->id,
            'customer_feedback',
        );

        return $feedback;
    }

    /** @return array{path:string,mime_type:string,size:int,width:?int,height:?int} */
    private function storeImage(TemporaryUploadedFile $image, CustomerFeedback $feedback): array
    {
        $realPath = $image->getRealPath();
        $dimensions = @getimagesize($realPath);
        if ($dimensions === false) {
            throw new DomainException('تعذر قراءة الصورة. أرفق ملف صورة صالحاً.');
        }
        $mime = $dimensions['mime'];

        if (! in_array($mime, self::ALLOWED_MIMES, true)) {
            throw new DomainException('يُسمح بصور JPG أو PNG أو WebP فقط.');
        }

        $size = $image->getSize();
        if ($size > self::MAX_IMAGE_BYTES) {
            throw new DomainException('حجم الصورة يتجاوز 5 ميغابايت.');
        }

        $width = $dimensions[0] ?? null;
        $height = $dimensions[1] ?? null;
        if (($width !== null && $width > self::MAX_DIMENSION) || ($height !== null && $height > self::MAX_DIMENSION)) {
            throw new DomainException('أبعاد الصورة تتجاوز 6000 بكسل.');
        }

        $bytes = $this->stripMetadata($realPath, $mime);
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
        $path = "feedback/{$feedback->id}/".Str::uuid().'.'.$extension;
        if (! Storage::disk('local')->put($path, $bytes)) {
            throw new DomainException('تعذر حفظ الصورة المرفقة. حاول مرة أخرى.');
        }

        return ['path' => $path, 'mime_type' => $mime, 'size' => strlen($bytes), 'width' => $width, 'height' => $height];
    }

    private function stripMetadata(string $path, string $mime): string
    {
        $source = match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };

        if (! $source) {
            throw new DomainException('تعذر معالجة الصورة بأمان. جرّب صورة أخرى.');
        }

        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($source, null, 85),
            'image/png' => imagepng($source, null, 6),
            'image/webp' => imagewebp($source, null, 85),
            default => false,
        };
        $bytes = ob_get_clean();
        imagedestroy($source);

        if (! $ok || $bytes === false || $bytes === '') {
            throw new DomainException('تعذر معالجة الصورة بأمان. جرّب صورة أخرى.');
        }

        return $bytes;
    }
}
