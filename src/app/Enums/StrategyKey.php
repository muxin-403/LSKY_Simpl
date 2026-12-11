<?php

namespace App\Enums;

/**
 * 存储驱动标识。
 *
 * 本 fork 保留本地、WebDAV 和 OpenList 驱动；图片一律经本站代理输出，不需要直连域名。
 * 不复用已移除驱动的编号（2..8、10），以免历史策略或备份被识别成其他驱动。
 *
 * 数值保持与历史一致（Local=1、Webdav=9）：曾用这些 key 落库的策略/备份在导入本版本后
 * 仍能正确解析，不会因为重新编号而指向别的驱动。
 */
final class StrategyKey
{
    /** @var int 本地 */
    const Local = 1;

    /** @var int WebDav */
    const Webdav = 9;

    /** @var int OpenList */
    const OpenList = 11;
}
