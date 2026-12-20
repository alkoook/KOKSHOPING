<?php

namespace App\Livewire\Admin\Feedback;

use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Models\CustomerFeedback;
use App\Models\CustomerFeedbackImage;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public string $type = '';

    public ?int $editingNotesId = null;

    public string $notes = '';

    public ?int $previewImageId = null;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatus(): void
    {
        $this->resetPage();
    }

    public function updatedType(): void
    {
        $this->resetPage();
    }

    public function setStatus(int $feedbackId, string $status, AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);
        $feedback = CustomerFeedback::query()->findOrFail($feedbackId);
        $next = FeedbackStatus::from($status);
        $previous = $feedback->status->value;
        $feedback->update(['status' => $next]);
        $audit->record('feedback.status_changed', $feedback, auth()->user(), oldValues: ['status' => $previous], newValues: ['status' => $next->value], request: request());
        $this->dispatch('kok-toast', type: 'success', message: 'تحدّثت حالة الملاحظة إلى «'.$next->label().'».');
    }

    public function toggleApprove(int $feedbackId, AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);
        $feedback = CustomerFeedback::query()->findOrFail($feedbackId);
        if (! $feedback->is_approved && (! $feedback->publication_consent || $feedback->type === FeedbackType::Complaint)) {
            $this->addError('approval', 'لا يمكن نشر شكوى أو ملاحظة لم يوافق صاحبها على النشر.');

            return;
        }
        $feedback->update(['is_approved' => ! $feedback->is_approved]);
        $audit->record('feedback.approval_changed', $feedback, auth()->user(), oldValues: ['is_approved' => ! $feedback->is_approved], newValues: ['is_approved' => $feedback->is_approved], request: request());
        $this->dispatch('kok-toast', type: 'success', message: $feedback->is_approved ? 'أُدرجت الملاحظة في الآراء المعروضة.' : 'أُزيلت الملاحظة من الآراء المعروضة.');
    }

    public function editNotes(int $feedbackId): void
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);
        $feedback = CustomerFeedback::query()->findOrFail($feedbackId);
        $this->editingNotesId = $feedback->id;
        $this->notes = $feedback->internal_notes ?? '';
    }

    public function saveNotes(AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);
        $this->validate(['notes' => ['nullable', 'string', 'max:5000'], 'editingNotesId' => ['required', 'integer']]);
        $feedback = CustomerFeedback::query()->findOrFail($this->editingNotesId);
        $previous = $feedback->internal_notes;
        $feedback->update(['internal_notes' => $this->notes ?: null]);
        $audit->record('feedback.notes_updated', $feedback, auth()->user(), oldValues: ['internal_notes' => $previous], newValues: ['internal_notes' => $feedback->internal_notes], request: request());
        $this->reset(['editingNotesId', 'notes']);
        $this->dispatch('kok-toast', type: 'success', message: 'حُفظت الملاحظة الداخلية.');
    }

    public function cancelNotes(): void
    {
        $this->reset(['editingNotesId', 'notes']);
    }

    public function previewImage(int $imageId): void
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);
        $this->previewImageId = $imageId;
    }

    public function closePreview(): void
    {
        $this->previewImageId = null;
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('feedback.manage'), 403);

        $feedback = CustomerFeedback::query()
            ->with('images')
            ->when($this->search !== '', fn ($query) => $query->where(function ($q) {
                $q->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('phone', 'like', '%'.$this->search.'%')
                    ->orWhere('message', 'like', '%'.$this->search.'%');
            }))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->when($this->type !== '', fn ($query) => $query->where('type', $this->type))
            ->latest('id')
            ->paginate(15);

        $previewImage = null;
        if ($this->previewImageId !== null) {
            $previewImage = CustomerFeedbackImage::query()->find($this->previewImageId);
        }

        return view('livewire.admin.feedback.index', [
            'feedback' => $feedback,
            'statuses' => FeedbackStatus::cases(),
            'types' => FeedbackType::cases(),
            'previewImage' => $previewImage,
        ])->layout('layouts.app', ['title' => 'آراء واقتراحات الزبائن']);
    }
}
