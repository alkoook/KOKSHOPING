<div class="store-shell store-feedback-page">
    <header class="store-page-heading store-page-heading-row">
        <div>
            <h1>آراؤكم واقتراحاتكم</h1>
            <p>مشاركتكم تصنع الفرق. أخبرنا برأيك أو اقتراحك أو شكواك وسنقرأ كل ملاحظة بعناية.</p>
        </div>
    </header>

    @if($submitted)
        <section class="store-prompt-state store-feedback-success" aria-live="polite" role="status">
            <span class="store-feedback-success-icon" aria-hidden="true"><x-storefront.icon name="check" /></span>
            <h2>وصلتنا ملاحظتك، شكراً لك</h2>
            <p>سنراجع ملاحظتك بعناية. إن أرفقت وسيلة تواصل فقد نتابع معك عند الحاجة.</p>
            <button type="button" wire:click="$set('submitted', false)" class="store-btn store-btn-primary mt-4">إرسال ملاحظة أخرى</button>
        </section>
    @else
        <form wire:submit="submit" class="store-feedback-layout" aria-label="نموذج الآراء والاقتراحات">
            <section class="store-feedback-form">
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="store-field"><span>الاسم (اختياري)</span><input wire:model="name" type="text" maxlength="120" class="store-input" placeholder="اسمك الكريم" autocomplete="name">@error('name')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                    <label class="store-field"><span>رقم الهاتف (اختياري)</span><input wire:model="phone" type="tel" maxlength="40" dir="ltr" class="store-input" placeholder="للتواصل معك عند الحاجة" autocomplete="tel">@error('phone')<small class="store-field-error">{{ $message }}</small>@enderror</label>
                </div>

                <fieldset class="store-field">
                    <legend class="store-label">نوع الملاحظة *</legend>
                    <div class="store-feedback-types">
                        <label class="store-feedback-type"><input type="radio" wire:model="type" value="suggestion"><span><x-storefront.icon name="tag" />اقتراح</span></label>
                        <label class="store-feedback-type"><input type="radio" wire:model="type" value="opinion"><span><x-storefront.icon name="home" />رأي</span></label>
                        <label class="store-feedback-type"><input type="radio" wire:model="type" value="complaint"><span><x-storefront.icon name="shield" />شكوى</span></label>
                    </div>
                    @error('type')<small class="store-field-error">{{ $message }}</small>@enderror
                </fieldset>

                <label class="store-field"><span>رسالتك *</span><textarea wire:model="message" rows="5" maxlength="5000" class="store-input resize-y" placeholder="اكتب رأيك أو اقتراحك أو شكواك هنا…" required></textarea>@error('message')<small class="store-field-error">{{ $message }}</small>@enderror</label>

                <div class="store-field">
                    <span>إرفاق صور (اختياري، حتى 5 صور)</span>
                    <input type="file" wire:model="images" accept="image/jpeg,image/png,image/webp" multiple class="store-input">
                    @error('images')<small class="store-field-error">{{ $message }}</small>@enderror
                    @error('images.*')<small class="store-field-error">{{ $message }}</small>@enderror
                    @if($images !== [])
                        <div class="store-feedback-previews" aria-label="معاينة الصور المرفقة">
                            @foreach($images as $index => $image)
                                @if(str_starts_with((string) $image->getMimeType(), 'image/'))
                                    <figure class="store-feedback-preview">
                                        <img src="{{ $image->temporaryUrl() }}" alt="معاينة الصورة {{ $loop->iteration }}" loading="lazy">
                                        <button type="button" wire:click="removeImage({{ $index }})" aria-label="إزالة الصورة {{ $loop->iteration }}">×</button>
                                    </figure>
                                @endif
                            @endforeach
                        </div>
                    @endif
                </div>

                <label class="store-feedback-consent"><input type="checkbox" wire:model="publicationConsent"><span>أوافق على عرض نص رأيي واسمي، إن أدخلته، بعد مراجعة المتجر. لا يُنشر رقم هاتفي أو صوري. هذا الخيار غير مطلوب لإرسال الملاحظة.</span></label>

                <input type="text" wire:model="website" class="store-honeypot" tabindex="-1" autocomplete="off" aria-hidden="true" aria-label="لا تملأ هذا الحقل">

                <button type="submit" class="store-btn store-btn-primary w-full" wire:loading.attr="disabled"><span wire:loading.remove wire:target="submit">إرسال الملاحظة</span><span wire:loading wire:target="submit">جارٍ الإرسال…</span></button>
            </section>

            <aside class="store-feedback-side">
                <p><x-storefront.icon name="shield" /><span><strong>خصوصيتك أولاً</strong><small>لا ننشر رقم هاتفك أو الشكاوى الخاصة للعموم أبداً.</small></span></p>
                <p><x-storefront.icon name="check" /><span><strong>كل ملاحظة تُقرأ</strong><small>يراجع فريق المتجر كل إرسال ويحوّله للفريق المختص.</small></span></p>
                <p><x-storefront.icon name="image" /><span><strong>صور آمنة</strong><small>تُخزَّن صورك بشكل خاص وتُفحص قبل الحفظ.</small></span></p>
            </aside>
        </form>
    @endif

    @if($approvedOpinions->isNotEmpty())
        <section class="store-feedback-wall" aria-label="آراء العملاء">
            <div class="store-section-heading"><div><h2>ماذا قال عملاؤنا</h2><p>آراء راجعها المتجر ووافق أصحابها على نشرها.</p></div></div>
            <div class="store-feedback-wall-grid">
                @foreach($approvedOpinions as $opinion)
                    <figure class="store-feedback-quote">
                        <blockquote>{{ $opinion->message }}</blockquote>
                        <figcaption>{{ $opinion->publicName() }}</figcaption>
                    </figure>
                @endforeach
            </div>
        </section>
    @endif
</div>
