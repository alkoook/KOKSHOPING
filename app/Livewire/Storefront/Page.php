<?php

namespace App\Livewire\Storefront;

use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Page extends Component
{
    public string $slug;

    public function mount(string $slug): void
    {
        abort_unless(array_key_exists($slug, $this->pages()), 404);
        $this->slug = $slug;
    }

    public function render(StorefrontSettings $settings): View
    {
        $page = $this->pages()[$this->slug];
        $content = $settings->get($page['key']);
        abort_if(blank($content), 404);

        return view('livewire.storefront.page', ['heading' => $page['title'], 'content' => $content])
            ->layout('layouts.store', ['title' => $page['title']]);
    }

    /** @return array<string, array{title: string, key: string}> */
    private function pages(): array
    {
        return [
            'about' => ['title' => 'من نحن', 'key' => 'storefront.page.about'],
            'delivery' => ['title' => 'معلومات التوصيل', 'key' => 'storefront.page.delivery'],
            'returns' => ['title' => 'سياسة الاستبدال والإرجاع', 'key' => 'storefront.page.returns'],
            'privacy' => ['title' => 'سياسة الخصوصية', 'key' => 'storefront.page.privacy'],
            'terms' => ['title' => 'الشروط والأحكام', 'key' => 'storefront.page.terms'],
            'contact' => ['title' => 'تواصل معنا', 'key' => 'storefront.page.contact'],
        ];
    }
}
