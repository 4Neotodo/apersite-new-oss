# Apersite New

面向摄影作品的 WordPress 展示框架，适合摄影师建立独立作品站，提供自定义主题、内容插件和可组合的媒体管理工具。初始独立版本：0.1.0。主题与插件内部版本沿用兼容性要求，和本仓库发布版本独立。

## 功能

- 精选作品轮播、相册网格、作品轮播和全屏展示；支持图像及视频、长图文说明、响应式布局和作品直达链接。
- 地域及专题组织、首页精选、作品评论和全站留言。
- 可配置背景音乐与页面切换；发行包不提供音乐内容。
- 媒体清单、校验、发布计划、复核，以及本地与可选兼容 S3 的对象存储驱动。
- 内容迁移、备份清单、部署规划和发布验证工具；不包含任何实际站点或账户。

## 本地试用（合成数据）

需要 Docker Compose v2、PowerShell 7+；可选 Python 3.11+、Node.js 20+ 运行离线测试。先选一个未占用的本地端口。Compose 使用独立项目名，默认只绑定回环地址。

```powershell
Copy-Item .env.example .env
# 如端口 8080 被占用，同步修改 .env 中 APER_HTTP_PORT、WP_HOME、WP_SITEURL。
./scripts/bootstrap-local.ps1
docker compose --profile tools run --rm wp-cli aper fixture load --file=/workspace/tests/fixtures/g2-content-fixture.json
docker compose --profile tools run --rm wp-cli aper fixture verify --file=/workspace/tests/fixtures/g2-content-fixture.json
```

启动后打开本地端口，按 WordPress 管理后台配置导航和作品。`tests/fixtures` 为合成示例，不能直接用于生产。`fixture load` 只应对独立本地测试站使用。停止仅使用本目录的 `docker compose down`，不需要删除数据卷。

## 媒体与部署工具

`python tools/media-publish/media_publish.py --help` 显示校验、计划、执行、复核及回滚命令。默认使用本地测试目录；`plan` 仅生成计划，不访问云存储。发布、复核和回滚若使用 r2 驱动，须配置自己的测试桶并显式设置 `APER_OSS_ENABLE_REAL_R2=1`，否则拒绝。不要在未审查清单时接入现有媒体库。任何云端行为均可能产生费用。

`tools/backup/`、`tools/migration/`、`tools/deployment/`、`tools/release/`、`tools/validation/` 提供清单及离线验证工具；示例环境为占位值、默认未授权，不会因打开仓库或运行本地测试而部署到远端。使用前阅读各工具 `--help`，不要把示例凭据/路径用于生产。

## 离线测试

```powershell
node --test tests/header-navigation-test.cjs tests/page-navigation-test.cjs tests/music-player-test.cjs
python -m unittest discover -s tools/deployment -p "test_*.py"
python -m unittest discover -s tools/release -p "test_*.py"
python -m unittest discover -s tools/validation -p "test_*.py"
```

完整 WordPress/PHP、真实浏览器交互、数据库和对象存储验收另需隔离实例；以上测试不对真实站点发起请求。

## 作者与依赖

by Aper。主题和核心插件文件标注 GPL-2.0-or-later，许可证全文见 `LICENSE-GPL-2.0.txt`。FanThink 字体及其版权声明按 SIL OFL 1.1 原许可保留，详见 `app/wp-content/themes/apersite-theme/assets/fonts/fanthink/LICENSE.txt`。WordPress、MariaDB、Nginx、PHP 和 WP-CLI 并非本项目作品，按各自许可证安装使用。图片、视频、音乐和品牌素材应由站点维护者提供并确保权利。初始样例仅含合成占位内容。许可证和通知不改变各第三方资产的现有授权。
