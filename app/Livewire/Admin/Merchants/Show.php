<?php

namespace App\Livewire\Admin\Merchants;

use App\Models\Merchant;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Show extends Component
{
    public Merchant $merchant;

    public function mount(Merchant $merchant): void
    {
        abort_unless(auth()->user()->can('merchants.view'), 403);
        $this->merchant = $merchant;
    }

    public function render(): View
    {
        $this->merchant->load(['subscriptions' => fn ($query) => $query->with('plan:id,name')->orderByDesc('starts_on')->orderByDesc('id')]);
        $currentSubscription = $this->merchant->subscriptions->first(fn ($subscription) => in_array($subscription->status->value, ['active', 'suspended'], true));

        return view('livewire.admin.merchants.show', compact('currentSubscription'))->layout('layouts.app', ['title' => $this->merchant->business_name]);
    }
}
