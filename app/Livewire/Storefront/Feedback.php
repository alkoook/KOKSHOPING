<?php

namespace App\Livewire\Storefront;

use App\Enums\FeedbackType;
use App\Models\CustomerFeedback;
use App\Services\CustomerFeedbackService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

class Feedback extends Component
{
    use WithFileUploads;

    public string $name = '';

    public string $phone = '';

    public string $type = 'suggestion';

    public string $message = '';

    public string $website = '';

    public bool $publicationConsent = false;

    /** @var list<TemporaryUploadedFile> */
    public array $images = [];

    public bool $submitted = false;

    public function submit(CustomerFeedbackService $feedback): void
    {
        if ($this->submitted) {
            return;
        }

        $validated = $this->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'type' => ['required', 'in:suggestion,opinion,complaint'],
            'message' => ['required', 'string', 'min:5', 'max:5000'],
            'website' => ['nullable', 'string', 'max:255'],
            'publicationConsent' => ['boolean'],
            'images' => ['array', 'max:5'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ], [
            'message.required' => 'اكتب رأيك أو اقتراحك.',
            'message.min' => 'اكتب رأيك في خمسة أحرف على الأقل.',
            'message.max' => 'الرسالة طويلة جداً.',
            'type.required' => 'اختر نوع الملاحظة.',
            'type.in' => 'نوع الملاحظة غير صالح.',
            'images.max' => 'الحد الأقصى خمس صور.',
            'images.*.image' => 'يجب أن يكون الملف صورة صالحة.',
            'images.*.mimes' => 'يُسمح بصور JPG أو PNG أو WebP فقط.',
            'images.*.max' => 'حجم الصورة يتجاوز 5 ميغابايت.',
            'images.*.dimensions' => 'أبعاد الصورة تتجاوز 6000 بكسل.',
            'name.max' => 'الاسم طويل جداً.',
            'phone.max' => 'رقم الهاتف طويل جداً.',
        ]);

        // Honeypot: silently ignore automated submissions.
        if (trim($validated['website'] ?? '') !== '') {
            $this->submitted = true;

            return;
        }

        $key = 'feedback:'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->addError('message', 'أرسلت عدداً كبيراً من الملاحظات. يرجى المحاولة لاحقاً.');

            return;
        }
        RateLimiter::hit($key, 600);

        try {
            $feedback->submit($validated['type'], $validated['message'], $validated['name'] ?: null, $validated['phone'] ?: null, $this->images, request()->ip(), $validated['publicationConsent']);
        } catch (DomainException $exception) {
            $this->addError('message', UserFacingMessage::fromException($exception));

            return;
        } catch (Throwable $exception) {
            Log::warning('تعذر حفظ ملاحظة عميل', ['type' => $exception::class]);
            $this->addError('message', 'تعذر إرسال الملاحظة الآن. حاول مجدداً بعد قليل.');

            return;
        }

        $this->reset(['name', 'phone', 'message', 'images', 'website', 'publicationConsent']);
        $this->type = 'suggestion';
        $this->submitted = true;
    }

    public function removeImage(int $index): void
    {
        unset($this->images[$index]);
        $this->images = array_values($this->images);
    }

    public function render(): View
    {
        $approvedOpinions = CustomerFeedback::query()
            ->where('is_approved', true)
            ->where('publication_consent', true)
            ->whereIn('type', [FeedbackType::Suggestion->value, FeedbackType::Opinion->value])
            ->latest('id')
            ->limit(9)
            ->get();

        return view('livewire.storefront.feedback', ['approvedOpinions' => $approvedOpinions])
            ->layout('layouts.store', [
                'title' => 'آراؤكم واقتراحاتكم',
                'metaDescription' => 'شاركنا رأيك أو اقتراحك أو شكواك لتحسين تجربة التسوق في متجرنا.',
            ]);
    }
}
