<?php

namespace App\Livewire\Admin\AuditLogs;

use App\Models\AuditLog;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $event = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function mount(): void
    {
        $this->dateFrom = now()->subDays(29)->toDateString();
        $this->dateTo = now()->toDateString();
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render(): View
    {
        $logs = AuditLog::query()->with('actor:id,name,email')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('event', 'like', '%'.$this->search.'%')->orWhereHas('actor', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('email', 'like', '%'.$this->search.'%'))))
            ->when($this->event !== '', fn ($query) => $query->where('event', $this->event))
            ->when($this->dateFrom !== '', fn ($query) => $query->whereDate('created_at', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn ($query) => $query->whereDate('created_at', '<=', $this->dateTo))
            ->latest('id')->paginate(25);

        return view('livewire.admin.audit-logs.index', [
            'logs' => $logs,
            'events' => AuditLog::query()->distinct()->orderBy('event')->limit(200)->pluck('event'),
        ])->layout('layouts.app', ['title' => 'سجل التدقيق']);
    }
}
