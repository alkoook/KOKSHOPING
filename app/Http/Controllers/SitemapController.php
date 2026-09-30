<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): Response
    {
        $categories = Category::query()->publiclyVisible()->orderBy('id')->limit(10000)->get(['slug', 'updated_at']);
        $products = Product::query()->published()->orderBy('id')->limit(10000)->get(['slug', 'updated_at']);

        return response()
            ->view('sitemap', compact('categories', 'products'))
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
