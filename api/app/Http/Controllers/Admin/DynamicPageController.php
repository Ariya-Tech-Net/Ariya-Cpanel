<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Pages\PanelPageResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DynamicPageController extends Controller
{
    public function __invoke(Request $request, PanelPageResolver $resolver): JsonResponse
    {
        $path = (string) preg_replace('/[?#].*$/', '', (string) $request->query('path', '/'));
        $segments = array_filter(explode('/', urldecode($path)), fn ($s) => $s !== '' && $s !== '.' && $s !== '..');

        $page = $resolver->resolve('/' . implode('/', $segments), $request);

        return $page
            ? response()->json(['page' => $page->toArray()])
            : response()->json(['page' => null, 'message' => 'Page not found.'], 404);
    }
}
