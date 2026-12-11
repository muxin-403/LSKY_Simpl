<?php

namespace App\Http\Requests\Admin;

use App\Enums\StrategyKey;
use App\Http\Requests\FormRequest;
use App\Models\Strategy;
use Illuminate\Validation\Rule;

class StrategyRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * 注意：这里**没有** configs.url / configs.queries —— 本 fork 的图片一律经本站代理
     * 输出（`Image::url()` 恒为 `/{key}.{ext}`），策略不再需要任何「访问域名」。
     *
     * @return array
     */
    public function rules()
    {
        $array = [
            'groups' => 'array',
            'name' => 'required|max:60',
            'intro' => 'max:2000',
            'key' => ['required', 'integer', Rule::in(array_keys(Strategy::DRIVERS))],
        ];

        return array_merge($array, match((int)$this->input('key')) {
            StrategyKey::Local => [
                'configs.root' => ['max:1000', function ($attribute, $value, $fail) {
                    if ($value) {
                        if (! is_dir($value)) {
                            return $fail('存储路径不存在');
                        }
                        if (! is_writeable($value)) {
                            return $fail('存储路径没有写入权限');
                        }
                    }
                }],
            ],
            StrategyKey::Webdav => [
                'configs.base_uri' => ['required', 'url'],
                'configs.username' => '',
                'configs.password' => '',
                // 认证方式由 Strategy::saving() 归一化到 1/2/4，这里不做 in 校验：
                // 历史数据里的空值一旦被 in:1,2,4 挡住，表单就再也保存不了了。
                'configs.auth_type' => '',
                'configs.prefix' => '',
            ],
            StrategyKey::OpenList => [
                'configs.base_uri' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', function ($attribute, $value, $fail) {
                    $parts = parse_url($value);
                    if (! isset($parts['host']) || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
                        $fail('OpenList 地址不能含用户信息、查询参数或片段');
                    }
                }],
                'configs.token' => [$this->isMethod('POST') ? 'required' : 'nullable', 'string', 'max:4096', 'regex:/\A[!-~]+\z/'],
                'configs.prefix' => ['bail', 'nullable', 'string', 'max:1000', function ($attribute, $value, $fail) {
                    if (str_contains($value, '\\') || preg_match('/[\x00-\x1f\x7f]/', $value) || array_intersect(['.', '..'], explode('/', $value))) {
                        $fail('OpenList 路径前缀必须使用 / 分隔，不能含 .、.. 或控制字符');
                    }
                }],
                'configs.chunk_size_mib' => ['required', 'integer', 'between:0,1024'],
            ],
            default => [],
        });
    }

    public function attributes()
    {
        $array = [
            'name' => '名称',
            'intro' => '简介',
            'key' => '策略',
        ];

        return array_merge($array, match((int)$this->input('key')) {
            StrategyKey::Local => [
                'configs.root' => '根目录路径',
            ],
            StrategyKey::Webdav => [
                'configs.base_uri' => '连接地址',
                'configs.username' => '用户名',
                'configs.password' => '密码',
                'configs.auth_type' => '认证方式',
                'configs.prefix' => '前缀',
            ],
            StrategyKey::OpenList => [
                'configs.base_uri' => 'OpenList 服务地址',
                'configs.token' => 'OpenList API 令牌',
                'configs.prefix' => 'OpenList 路径前缀',
                'configs.chunk_size_mib' => 'OpenList 分片大小',
            ],
            default => [],
        });
    }
}
