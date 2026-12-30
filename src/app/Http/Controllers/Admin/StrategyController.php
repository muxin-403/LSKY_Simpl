<?php

namespace App\Http\Controllers\Admin;

use App\Enums\StrategyKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StrategyRequest;
use App\Models\Strategy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class StrategyController extends Controller
{
    public function index(Request $request): View
    {
        $keywords = $request->query('keywords');
        $strategies = Strategy::query()->when($keywords, function (Builder $builder, $keywords) {
            $builder->where('name', 'like', "%{$keywords}%")->orWhere('intro', 'like', "%{$keywords}%");
        })->withCount('images')->withSum('images', 'size')->latest()->paginate();

        $strategies->appends(compact('keywords'));

        return view('admin.strategy.index', compact('strategies'));
    }

    public function add(): View
    {
        return view('admin.strategy.add');
    }

    public function edit(Request $request): View
    {
        /** @var Strategy $strategy */
        $strategy = Strategy::query()->findOrFail($request->route('id'));
        return view('admin.strategy.edit', compact('strategy'));
    }

    public function create(StrategyRequest $request): Response
    {
        $validated = $request->validated();
        $strategy = new Strategy($validated);
        DB::transaction(function () use ($strategy, $validated) {
            $strategy->save();
            $strategy->groups()->attach($validated['groups'] ?? []);
        });
        return $this->success('创建成功');
    }

    public function update(StrategyRequest $request): Response
    {
        $validated = $request->validated();
        /** @var Strategy $strategy */
        $strategy = Strategy::query()->findOrFail($request->route('id'));
        if ($strategy->key !== (int) $validated['key']) {
            return $this->fail('不能更改已有策略的存储方式，请创建新策略');
        }
        if ($strategy->key === StrategyKey::OpenList && empty($validated['configs']['token'])) {
            $existingToken = $strategy->configs?->get('token');
            if (! is_string($existingToken) || $existingToken === '' || rtrim($validated['configs']['base_uri'], '/') !== rtrim((string) $strategy->configs->get('base_uri'), '/')) {
                return $this->fail('请填写 OpenList API 令牌；更换服务地址时必须重新填写');
            }
            $validated['configs']['token'] = $existingToken;
        }
        $strategy->fill($validated);
        DB::transaction(function () use ($strategy, $validated) {
            $strategy->save();
            $strategy->groups()->sync($validated['groups'] ?? []);
        });
        if ($strategy->wasChanged('configs') || $strategy->wasChanged('key')) {
            foreach ($strategy->images()->with('object')->select('id', 'key', 'extension', 'object_id')->cursor() as $image) {
                app(\App\Services\ImageDelivery::class)->evictView($image);
            }
        }
        return $this->success('保存成功');
    }

    public function delete(Request $request): Response
    {
        /** @var Strategy $strategy */
        if ($strategy = Strategy::query()->find($request->route('id'))) {
            $images = $strategy->images()->with('object')->select('id', 'key', 'extension', 'object_id')->get();
            foreach ($images as $image) {
                app(\App\Services\ImageDelivery::class)->evictView($image);
            }
            DB::transaction(function () use ($strategy) {
                $strategy->images()->update(['strategy_id' => null]);
                $strategy->delete();
            });
            foreach ($images as $image) {
                app(\App\Services\ImageDelivery::class)->evictView($image);
            }
        }
        return $this->success('删除成功');
    }
}
