<?php

namespace App\Livewire\Admin\Setup;

use App\Services\CommercialInitializationService;
use App\Services\CommercialReadinessService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Readiness extends Component
{
    public bool $confirmStandard = false;

    public function initializeMissingStandard(CommercialInitializationService $initialization): void
    {
        $this->authorizeAccess();
        $this->validate(['confirmStandard' => ['accepted']]);

        try {
            $result = $initialization->initialize(auth()->user());
        } catch (DomainException $exception) {
            $this->addError('standard', UserFacingMessage::fromException($exception));

            return;
        }

        $this->dispatch('kok-toast', type: $result['skipped'] > 0 ? 'warning' : 'success',
            message: $result['skipped'] > 0 ? __('setup.success.standard_skipped', ['count' => $result['skipped']]) : __('setup.success.standard'));
    }

    public function render(CommercialReadinessService $readiness): View
    {
        $this->authorizeAccess();

        return view('livewire.admin.setup.readiness', ['items' => $readiness->incomplete()])
            ->layout('layouts.app', ['title' => __('setup.readiness_title')]);
    }

    private function authorizeAccess(): void
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->hasRole('Super Admin')
            && auth()->user()?->can('accounting.configuration.manage'), 403);
    }
}
