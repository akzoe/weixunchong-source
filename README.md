# 微寻宠源代码快照

此版本供代码审阅和离线测试使用。未附带生产配置、用户资料、历史记录或电子书。图片使用测试占位图，不能用来核对上线视觉效果。请勿用于真实订单、支付、对外通知或生产部署。部署入口已禁用，保留的示例和脚本用于测试发布约束。

## 检查入口

使用 PHP 7.4.33 和 Node.js 24。PHP 7.4 已过官方支持期，仅在隔离测试环境中使用。先运行 `php composer.phar install` 和 `npm ci`，再运行 `npx playwright install --with-deps chromium`。PHPUnit 依赖由测试入口按锁文件安装。

- `php composer.phar validate --strict` 校验依赖声明。
- `php composer.phar lint` 执行静态检查。
- `bash tools/run-phpunit.sh --testsuite unit` 运行 JavaScript 行为测试与 PHPUnit 单元测试。
- `python3 .wf-dune/check-map.py` 检查付款确认页与实现和验证入口的对应关系。

GitHub Actions 工作流配置为在标准 Ubuntu 主机运行静态检查与单元测试。仅处理主分支推送、同仓库拉取请求和手动触发。数据库集成测试需要单独的测试库与授权。浏览器验证停在确认付款前，支付状态以服务端校验为准。

- `python3 tools/generate_filemap.py --validate-only` 核对已跟踪文件与页面清单。
- `python3 -B tools/reconcile_payments.py --help` 显示本地 TSV 对账格式。只使用合成样本，账单和输出均不得提交。

## 后台测试

密码登录默认关闭。旧配置、旧环境变量与 `auth` 下的登录字段均不能启用密码登录。仅在隔离环境中通过 `DASHBOARD_CONFIG_PATH` 指向仓库外的专用 PHP 配置文件。返回数组中的 `snapshot_password_login` 必须同时提供布尔值 `enabled = true`、新的 `username` 和为独立测试口令新生成的 `password_hash`。不要复用旧账号或口令。停用后请求重新加载配置时，密码会话无法通过实时权限复核。二次确认和微信身份校验继续使用各自的配置。

浏览器测试夹具仅在本地 PHP 内置服务器的 testing 环境中读取 `SNAPSHOT_TEST_USERNAME` 和 `SNAPSHOT_TEST_PASSWORD_HASH`。不得对外提供测试服务。定时任务仅供查看，禁止安装。

## 代码与资料

`index.php` 是前台入口，`admin/index.php` 是管理入口，`track.php` PV pixel 处理独立的访问统计请求。长期交接入口统一在 `README.md`。项目说明、产品边界及术语见 `README.md` / `LEGAL.md` / `CONTEXT.md`。

`bash tools/build-handoff-package.sh` 生成本地交接包。真实密钥资料仅在明确授权时单独交付，不得放入仓库或交接包。

项目自有源码保留所有权利，未授予开源许可。第三方依赖按各自许可使用，前端组件说明见 `assets/home/THIRD_PARTY.txt`。Composer 2.9.7 来自官方发布包，保留其内附许可。
