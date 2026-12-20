# Changelog

遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.0.0/) 与 [语义化版本](https://semver.org/lang/zh-CN/)。

## [1.1.0] - 2026-12-20

### Added
- **SSRF 防护（`UrlGuard`）**：URL 上传的协议白名单（仅 http/https）、内网/保留地址段拦截
  （IPv4 13 段 + IPv6 ULA/link-local/multicast/IPv4-mapped，含云元数据 169.254.169.254）、
  手动逐跳重定向校验、`CURLOPT_RESOLVE` IP 钉住防 DNS rebinding、开启 TLS 证书验证；
  新增配置 `allowPrivateNetwork`（默认 false）与 `blockedHosts`。
- **扩展名白名单**：组件配置 `allowedExtensions` + `prepare()` options 单次覆盖，空数组不限制（向后兼容）。
- **真去重（秒传）**：存储路径改为内容哈希确定性路径 `{prefix}/{hashKey前2位}/{hashKey}.{ext}`，
  `prepare()` 探测已存在 → `commit()` 跳过实际上传直接回填 URL；`FileInfo::deduplicated` 标记命中；
  新增 `deduplicate` 开关；显式 `storagePath` 视为覆盖上传、自动跳过去重；探测失败不阻塞上传。
- **单驱动重试**：`retryCount`（默认 3）+ `retryBaseDelay`（默认 200ms）指数退避，仅瞬时异常重试；
  重试耗尽才跨驱动故障转移（每个渠道都享受完整重试预算）。
- **`FileNotFoundException`**：继承 `DownloadException`（旧 catch 无需修改），用于"文件不存在"语义。
- **PHPUnit 测试套件**：119 tests / 228 assertions，零网络零真实云 API（mock 驱动），
  覆盖 SSRF/恶意扫描/路径安全/去重/重试/故障转移/两阶段 API。

### Fixed
- **PHP 7.4 兼容**：`str_contains`/`str_starts_with`（9 处）与 `mixed` 类型声明全部替换为 7.4 等价写法，
  与 composer.json `php >= 7.4` 声明一致（原代码在 7.4 环境直接 Fatal Error）。
- **任意本地文件读取漏洞**：`prepare()` 的 `is_file()` 会识别 PHP 流包装器，
  `upload('file:///etc/passwd')` 可读取服务器任意文件——已拒绝带协议前缀的字符串源。
- **空字节检测形同虚设**：`checkNullBytes()` 只查临时路径（PHP 生成、不可能含空字节），
  现已优先检查 `originalName`（截断攻击 `evil.php\x00.jpg` 的真正注入点）。
- **GIFAR 检测从不触发**：`checkGifarAttack()` 用临时路径取扩展名（永远为空）——现传 `originalName`；
  并改为 64KB 分块扫描（块间 3 字节重叠防跨块漏检），大文件不再全量进内存。
- **local 来源用户原文件被误删**：`PreparedFile` 新增 `ownsTempFile`，仅 url/base64 来源清理临时文件。
- **`LocalDriver::listDir()` 未定义变量 `$maxKeys`**（运行期必炸）：新增 `maxKeys` 属性（默认 1000）。
- `LocalDriver::copy()` 缺失 `StorageException` 导入；`transfer()` 引用不存在的 `$src->path`（应为 `basePath`）。
- `getFullPath()` 前缀比较不带分隔符（`/uploads_evil` 误判为 `/uploads` 内）；文件不存在分支补充父目录校验。
- `@mkdir` 静默失败改为显式抛异常；`basePath`/`tempDir` 支持 Yii 别名。
- 源类型判定顺序：`is_file()` 先于 `isBase64()`（`DSC000123456` 类文件名不再被误判为 base64）；
  base64 门槛 100→12 字节 + 4 倍数校验（小文件 base64 上传可用）。

### Changed
- **QiniuDriver 迁移到统一 HTTP 层**：两处裸 `curl_init` 改用 `sendRequest()`（可统一超时/日志/mock）；
  下载改流式写盘（`outputFile`），大文件不再整包进内存。
- 临时目录权限 0755 → 0700（防多用户服务器读取上传中的敏感文件）。
- 所有驱动 `__debugInfo()` 屏蔽 `secretId`/`secretKey`（FtpDriver 额外屏蔽 `password`），
  var_dump/日志序列化不再泄漏凭据。
- ffprobe 路径查找加静态缓存（不再每次 inspect 都 `which`）。

## [1.0.0]

- 初始版本：7 驱动（Local/OSS/COS/OBS/TOS/Qiniu/FTP）+ 两阶段上传 + 恶意扫描 + 故障转移。
