<?php

namespace App\Livewire\Admin\Setup;

use App\Services\CommercialReadinessService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Readiness extends Component
{
    public function render(CommercialReadinessService $readiness): View
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->hasRole('Super Admin')
            && auth()->user()?->can('accounting.configuration.manage'), 403);

        return view('livewire.admin.setup.readiness', ['items' => $readiness->incomplete()])
            ->layout('layouts.app', ['title' => __('setup.readiness_title')]);
    }
}
