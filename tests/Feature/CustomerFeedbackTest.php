<?php

use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Jobs\SendTelegramMessage;
use App\Livewire\Admin\Feedback\Index as FeedbackIndex;
use App\Livewire\Storefront\Feedback as StorefrontFeedback;
use App\Models\AdminNotification;
use App\Models\CustomerFeedback;
use App\Models\CustomerFeedbackImage;
use App\Models\Setting;
use App\Models\User;
use App\Services\CustomerFeedbackService;
use App\Services\TelegramService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    Storage::fake('local');
});

test('guests can submit feedback anonymously with an attached image', function () {
    $image = UploadedFile::fake()->image('shop.jpg', 800, 600);

    Livewire::test(StorefrontFeedback::class)
        ->set('name', 'أحمد')
        ->set('phone', '0933000000')
        ->set('type', 'suggestion')
        ->set('message', 'أقترح إضافة توصيل مجاني للطلبات الكبيرة.')
        ->set('images', [$image])
        ->call('submit')
        ->assertSet('submitted', true)
        ->assertHasNoErrors();

    $feedback = CustomerFeedback::query()->firstOrFail();
    expect($feedback->name)->toBe('أحمد')
        ->and($feedback->phone)->toBe('0933000000')
        ->and($feedback->type)->toBe(FeedbackType::Suggestion)
        ->and($feedback->status)->toBe(FeedbackStatus::New)
        ->and($feedback->is_approved)->toBeFalse()
        ->and($feedback->publication_consent)->toBeFalse()
        ->and($feedback->images)->toHaveCount(1);

    $stored = $feedback->images->first();
    expect(str_starts_with($stored->path, 'feedback/'))->toBeTrue()
        ->and(Storage::disk('local')->exists($stored->path))->toBeTrue();
});

test('message is required with a minimum length and type must be valid', function () {
    Livewire::test(StorefrontFeedback::class)
        ->set('message', '')
        ->call('submit')
        ->assertHasErrors('message');

    Livewire::test(StorefrontFeedback::class)
        ->set('type', 'invalid')
        ->set('message', 'رأي قصير')
        ->call('submit')
        ->assertHasErrors('type');
});

test('a guest may explicitly consent to publishing an opinion without exposing contact details', function () {
    Livewire::test(StorefrontFeedback::class)
        ->set('name', 'سارة')
        ->set('phone', '0999123456')
        ->set('type', 'opinion')
        ->set('message', 'أعجبتني سرعة تجهيز الطلب.')
        ->set('publicationConsent', true)
        ->call('submit')
        ->assertSet('submitted', true);

    $feedback = CustomerFeedback::query()->firstOrFail();
    expect($feedback->publication_consent)->toBeTrue()
        ->and($feedback->is_approved)->toBeFalse();

    $feedback->update(['is_approved' => true]);
    $this->get(route('storefront.feedback'))
        ->assertOk()
        ->assertSee('أعجبتني سرعة تجهيز الطلب.')
        ->assertSee('سارة')
        ->assertDontSee('0999123456');
});

test('at most five images and only real images are accepted', function () {
    $images = [];
    for ($i = 0; $i < 6; $i++) {
        $images[] = UploadedFile::fake()->image("img{$i}.jpg", 200, 200);
    }

    Livewire::test(StorefrontFeedback::class)
        ->set('type', 'opinion')
        ->set('message', 'رأي حول جودة التغليف.')
        ->set('images', $images)
        ->call('submit')
        ->assertHasErrors('images');

    $nonImage = UploadedFile::fake()->create('notes.txt', 100, 'text/plain');
    Livewire::test(StorefrontFeedback::class)
        ->set('type', 'opinion')
        ->set('message', 'رأي حول جودة التغليف.')
        ->set('images', [$nonImage])
        ->call('submit')
        ->assertHasErrors('images.0');
});

test('honeypot submissions are silently ignored', function () {
    Livewire::test(StorefrontFeedback::class)
        ->set('website', 'https://spam.example')
        ->set('type', 'suggestion')
        ->set('message', 'هذه محاولة آلية')
        ->call('submit')
        ->assertSet('submitted', true);

    expect(CustomerFeedback::query()->count())->toBe(0);
});

test('duplicate submissions within the window are rejected', function () {
    $service = app(CustomerFeedbackService::class);
    $service->submit('opinion', 'هذه ملاحظة مكررة للتحقق من المنع.', null, null, [], '127.0.0.1');

    expect(fn () => $service->submit('opinion', 'هذه ملاحظة مكررة للتحقق من المنع.', null, null, [], '127.0.0.1'))
        ->toThrow(DomainException::class);
});

test('feedback management requires its permission', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.feedback.index'))->assertForbidden();

    $user->givePermissionTo('feedback.manage');
    Livewire::actingAs($user)->test(FeedbackIndex::class)->assertOk();
});

test('administrators can change status approve and add internal notes with audit', function () {
    $user = User::factory()->create();
    Permission::findOrCreate('feedback.manage', 'web');
    $user->givePermissionTo('feedback.manage');
    $feedback = CustomerFeedback::factory()->create(['type' => 'opinion', 'publication_consent' => true]);

    Livewire::actingAs($user)->test(FeedbackIndex::class)
        ->call('setStatus', $feedback->id, 'resolved')
        ->call('toggleApprove', $feedback->id)
        ->call('editNotes', $feedback->id)
        ->set('notes', 'تواصلنا مع العميل هاتفياً')
        ->call('saveNotes')
        ->assertHasNoErrors();

    $feedback->refresh();
    expect($feedback->status)->toBe(FeedbackStatus::Resolved)
        ->and($feedback->is_approved)->toBeTrue()
        ->and($feedback->internal_notes)->toBe('تواصلنا مع العميل هاتفياً');
});

test('public display excludes complaints and never exposes phone numbers', function () {
    $opinion = CustomerFeedback::factory()->create(['type' => 'opinion', 'is_approved' => true, 'publication_consent' => true, 'phone' => '0999111222', 'message' => 'تجربة ممتازة مع المتجر']);
    $complaint = CustomerFeedback::factory()->create(['type' => 'complaint', 'is_approved' => true, 'phone' => '0999333444', 'message' => 'شكوى خاصة لا تنشر']);

    $this->get(route('storefront.feedback'))
        ->assertOk()
        ->assertSee('تجربة ممتازة مع المتجر')
        ->assertDontSee('شكوى خاصة لا تنشر')
        ->assertDontSee('0999111222')
        ->assertDontSee('0999333444');
});

test('feedback images are private and require authorization', function () {
    $image = UploadedFile::fake()->image('private.jpg', 400, 400);
    Livewire::test(StorefrontFeedback::class)
        ->set('type', 'opinion')
        ->set('message', 'رأي مع صورة مرفقة.')
        ->set('images', [$image])
        ->call('submit');

    $feedbackImage = CustomerFeedbackImage::query()->firstOrFail();

    $this->get(route('admin.feedback.image', $feedbackImage))->assertRedirect(route('login'));

    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('feedback.manage', 'web');
    $user->givePermissionTo('feedback.manage');
    $this->actingAs($user)->get(route('admin.feedback.image', $feedbackImage))->assertOk();
});

test('anonymous submissions are limited without persisting the sixth message', function () {
    $key = 'feedback:127.0.0.1';
    RateLimiter::clear($key);
    RateLimiter::hit($key, 600);
    RateLimiter::hit($key, 600);
    RateLimiter::hit($key, 600);
    RateLimiter::hit($key, 600);
    RateLimiter::hit($key, 600);

    Livewire::test(StorefrontFeedback::class)
        ->set('message', 'اقتراح جديد لاختبار حد الإرسال.')
        ->call('submit')
        ->assertHasErrors('message');

    expect(CustomerFeedback::query()->count())->toBe(0);
    RateLimiter::clear($key);
});

test('telegram notification event is registered for feedback', function () {
    expect(in_array('customer_feedback', TelegramService::EVENTS, true))->toBeTrue();
});

test('feedback creates a permission-scoped admin notification and has its own telegram toggle', function () {
    Queue::fake([SendTelegramMessage::class]);
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('feedback.manage', 'web');
    $user->givePermissionTo('feedback.manage');
    Setting::query()->create(['key' => 'telegram.enabled', 'value' => '1', 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    Setting::query()->create(['key' => 'telegram.event.customer_feedback', 'value' => '1', 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);

    app(CustomerFeedbackService::class)->submit('suggestion', 'اقتراح جديد بشأن التغليف.', null, null, [], '127.0.0.1');

    expect(AdminNotification::query()->where('user_id', $user->id)->where('kind', 'feedback')->exists())->toBeTrue()
        ->and(app(TelegramService::class)->enabledFor('customer_feedback'))->toBeTrue();
    $this->actingAs($user)->get(route('admin.feedback.index'))->assertOk();
});

test('publication requires customer consent and complaints remain private', function () {
    $user = User::factory()->create();
    Permission::findOrCreate('feedback.manage', 'web');
    $user->givePermissionTo('feedback.manage');
    $opinion = CustomerFeedback::factory()->create(['type' => 'opinion', 'message' => 'رأي خاص بلا موافقة']);
    $complaint = CustomerFeedback::factory()->create(['type' => 'complaint', 'publication_consent' => true, 'message' => 'شكوى لا تنشر']);

    Livewire::actingAs($user)->test(FeedbackIndex::class)->call('toggleApprove', $opinion->id)->assertHasErrors('approval');
    Livewire::actingAs($user)->test(FeedbackIndex::class)->call('toggleApprove', $complaint->id)->assertHasErrors('approval');

    expect($opinion->fresh()->is_approved)->toBeFalse()
        ->and($complaint->fresh()->is_approved)->toBeFalse();
    $this->get(route('storefront.feedback'))->assertDontSee('رأي خاص بلا موافقة')->assertDontSee('شكوى لا تنشر');
});

test('failed image processing rolls back feedback and removes stored images', function () {
    $valid = UploadedFile::fake()->image('first.png', 100, 100);
    $invalid = UploadedFile::fake()->createWithContent('broken.png', 'not-an-image');
    Storage::disk('local')->put('livewire-tmp/first.png', file_get_contents($valid->getRealPath()));
    Storage::disk('local')->put('livewire-tmp/broken.png', file_get_contents($invalid->getRealPath()));

    expect(fn () => app(CustomerFeedbackService::class)->submit('suggestion', 'اقتراح مع صورتين.', null, null, [new TemporaryUploadedFile('first.png', 'local'), new TemporaryUploadedFile('broken.png', 'local')], '127.0.0.1'))
        ->toThrow(DomainException::class);

    expect(CustomerFeedback::query()->count())->toBe(0)
        ->and(CustomerFeedbackImage::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('feedback'))->toBe([]);
});
