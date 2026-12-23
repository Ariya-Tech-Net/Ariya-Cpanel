<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Repositories\ServerRepository;
use Illuminate\Http\JsonResponse;

class HomeController extends Controller
{
    public function __invoke(ServerRepository $server): JsonResponse
    {
        return response()->json($server->home());
    }
}
