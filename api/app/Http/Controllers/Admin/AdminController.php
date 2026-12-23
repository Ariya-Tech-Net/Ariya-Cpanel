<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Schemas\Admin\AdminTable;
use App\Services\Activity;
use AriyaTech\DynamicUI\Models\Table\TableFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->all();
        if (is_string($filters['filters'] ?? null)) {
            $filters['filters'] = json_decode($filters['filters'], true) ?: [];
        }
        $page = TableFilter::for((new AdminTable)->build())->apply(Admin::query(), $filters);
        $page->setCollection($page->getCollection()->map(fn ($a) => AdminTable::row($a)));

        return response()->json(['admins' => $page]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|unique:admins,email',
            'password' => 'required|string|min:10',
        ]);
        $admin = Admin::query()->create($data);
        Activity::log('admin.create', $admin->email);

        return response()->json(['message' => "{$admin->name} can now sign in.", 'id' => $admin->id]);
    }

    public function update(Request $request, Admin $admin): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => ['required', 'email', Rule::unique('admins', 'email')->ignore($admin->id)],
            'password' => 'nullable|string|min:10',
        ]);
        if (empty($data['password'])) {
            unset($data['password']);
        }
        $admin->update($data);
        Activity::log('admin.update', $admin->email);

        return response()->json(['message' => 'Admin saved.', 'id' => $admin->id]);
    }

    public function destroy(Request $request, Admin $admin): JsonResponse
    {
        if ($admin->is($request->user())) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }
        $admin->tokens()->delete();
        $admin->delete();
        Activity::log('admin.delete', $admin->email);

        return response()->json(['message' => 'Admin deleted.']);
    }
}
