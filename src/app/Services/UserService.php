<?php

namespace App\Services;

use App\Models\User;

class UserService
{
    /**
     * 删除图片以及物理文件，返回已删除数量
     * 考虑到删除磁盘文件、服务器内部请求第三方删除接口比较消耗资源，传入的主键不应过多
     * TODO 改进循环中更新数据
     *
     * @param array $keys
     * @param User|null $user 传入用户数据则会根据用户id过滤
     * @param string $field
     * @return int
     */
    public function deleteImages(array $keys, ?User $user = null, string $field = 'id'): int
    {
        return app(ImageDeletionService::class)->deleteImages($keys, $user, $field);
    }
}
