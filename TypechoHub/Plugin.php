<?php

namespace TypechoPlugin\TypechoHub;

use Typecho\Common;
use Typecho\Cookie;
use Typecho\Db;
use Typecho\Plugin\PluginInterface;
use Typecho\Response;
use Typecho\Router;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Password;
use Typecho\Widget\Helper\Form\Element\Radio;
use Typecho\Widget\Helper\Form\Element\Text;
use Typecho\Widget\Helper\Form\Element\Textarea;
use Typecho\Widget\Helper\Layout;
use Utils\Helper;
use Widget\Notice;
use Widget\Security;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * TypechoHub 免费版：文章页静态化 + 结构化数据 + 评论系统接入（原生 / Garrul / Waline / Twikoo / Artalk / Giscus / 自定义代码）。
 *
 * 文章发布/更新时预生成静态 HTML，Nginx 直接输出，不经过 PHP 和数据库。
 * 仅针对公开且无密码的文章（type=post、status=publish、password 为空）。
 * 静态文件按 URL 路径镜像存放在 <static_root>/<文章 URL 路径>/index.html，
 * 例如 https://example.com/blog/archives/123/ 保存为 <static_root>/blog/archives/123/index.html。
 *
 * @package TypechoHub
 * @author OldLeo
 * @version 1.0
 * @link https://oldleo.com/typechohub/
 */
class Plugin implements PluginInterface
{
    private const VERSION = '1.0';
    private const EDITION = 'free';
    private const STATIC_DIR = '_static';
    private const MANIFEST_FILE = '.manifest.json';
    private const STATUS_FILE = '.status.json';
    private const LOCK_FILE = '.jtsr.lock';
    private const NONCE_PARAM = '__jtsr';
    private const NONCE_META = 'jtsr-nonce';
    private const MIN_PHP = '7.4.0';
    private const MIN_TYPECHO = '1.2.0';
    private const CF_API = 'https://api.cloudflare.com/client/v4';
    private const CF_BATCH = 100;

    /**
     * 待处理队列：cid => 'build' | 'delete'
     *
     * @var array<int, string>
     */
    private static $queue = [];

    /**
     * @var bool
     */
    private static $shutdownRegistered = false;

    /**
     * 动态渲染时记录当前单篇文章对象，供输出缓冲回调替换评论区
     *
     * @var mixed
     */
    private static $singleArchive = null;

    /**
     * 本次请求中变动文章原来所在的分类 / 标签：cid => ['category' => [...], 'tag' => [...]]
     *
     * @var array<int, array{category:int[],tag:int[]}>
     */
    private static $listMids = [];

    /**
     * 本次请求中变动文章原来的发布时间：cid => created（用于重建相邻文章）
     *
     * @var array<int, int>
     */
    private static $createdAt = [];

    /**
     * 后台改分类 / 标签时记录的变动前状态
     *
     * @var array|null
     */
    private static $metasWatch = null;

    /**
     * 本次请求是否已安排每日整站重建
     *
     * @var bool
     */
    private static $dailyScheduled = false;

    /**
     * 本次请求待清除 Cloudflare 缓存的网址
     *
     * @var array<string,bool>
     */
    private static $cfUrls = [];

    /**
     * 是否已注册 Cloudflare 清除
     *
     * @var bool
     */
    private static $cfFlushRegistered = false;

    /**
     * 整站操作进行中：不逐个记网址，结束后整体清除
     *
     * @var bool
     */
    private static $cfBulk = false;

    /**
     * 本次请求要在首页插入的网站身份 <script>
     *
     * @var string
     */
    private static $identityTag = '';

    // ---------------------------------------------------------------- 生命周期

    /**
     * 激活插件，注册钩子
     *
     * @return string
     */
    public static function activate()
    {
        if (version_compare(PHP_VERSION, self::MIN_PHP, '<')) {
            throw new \Typecho\Plugin\Exception(_t('TypechoHub 需要 PHP %s 或更高版本，当前服务器是 PHP %s。请先在宝塔（软件商店 → PHP）或主机面板里把本站切换到 PHP %s 以上再启用。', self::MIN_PHP, PHP_VERSION, self::MIN_PHP));
        }
        if (version_compare(self::typechoVersion(), self::MIN_TYPECHO, '<')) {
            throw new \Typecho\Plugin\Exception(_t('TypechoHub 需要 Typecho %s 或更高版本，当前是 %s。', self::MIN_TYPECHO, self::typechoVersion()));
        }

        $post =\Typecho\Plugin::factory('Widget\Contents\Post\Edit');
        $post->finishPublish = [__CLASS__, 'onFinishPublish'];
        $post->finishMark = [__CLASS__, 'onFinishMark'];
        $post->finishDelete = [__CLASS__, 'onFinishDelete'];
        $post->delete = [__CLASS__, 'onBeforeDelete'];

        $page = \Typecho\Plugin::factory('Widget\Contents\Page\Edit');
        $page->finishPublish = [__CLASS__, 'onPageFinishPublish'];
        $page->finishMark = [__CLASS__, 'onPageFinishMark'];
        $page->finishDelete = [__CLASS__, 'onPageFinishDelete'];

        // 编辑器“自定义字段”里的“不生成静态页”选项（文章、独立页面编辑器各自触发）
        \Typecho\Plugin::factory('Widget\Contents\Post\Edit')->getDefaultFieldItems = [__CLASS__, 'onDefaultFieldItems'];
        $page->getDefaultFieldItems = [__CLASS__, 'onDefaultFieldItems'];

        $feedback = \Typecho\Plugin::factory('Widget\Feedback');
        $feedback->finishComment = [__CLASS__, 'onFeedbackFinishComment'];

        $comments = \Typecho\Plugin::factory('Widget\Comments\Edit');
        $comments->mark = [__CLASS__, 'onCommentMark'];
        $comments->finishDelete = [__CLASS__, 'onCommentFinishDelete'];
        $comments->finishEdit = [__CLASS__, 'onCommentChanged'];
        $comments->finishComment = [__CLASS__, 'onCommentChanged'];

        \Typecho\Plugin::factory('Widget\Archive')->header = [__CLASS__, 'onArchiveHeader'];
        \Typecho\Plugin::factory('index.php')->begin = [__CLASS__, 'onIndexBegin'];

        return _t('TypechoHub 已启用。请到插件设置页确认静态目录，并按说明在 Nginx 伪静态配置中加入静态化规则。');
    }

    /**
     * 禁用插件
     *
     * @return string
     */
    public static function deactivate()
    {
        // 注意：Typecho 禁用插件时会自动删除插件设置；本插件不在数据库里另存备份，需要保留设置请先“导出设置”
        $purge = false;
        try {
            $purge = (string) self::settings()->uninstall_purge === '1';
        } catch (\Throwable $e) {
            $purge = false;
        }
        if ($purge) {
            $count = 0;
            try {
                $count = self::purgeAllData();
                self::cfPurgeSite();
            } catch (\Throwable $e) {
                self::log('uninstall purge error: ' . $e->getMessage());
            }
            return _t('TypechoHub 已禁用，并已删除全部数据：%d 个静态文件、运行记录和插件设置。如果不再使用，请到宝塔（网站 → 设置 → 伪静态）删掉 TypechoHub 的 Nginx 规则；规则留着也不会出错，页面会走动态输出。', $count);
        }
        return _t('TypechoHub 已禁用。已生成的静态文件仍然保留，Nginx 规则仍会输出它们；插件设置已按 Typecho 规则清除，重新启用后可在“其它设置”里导入之前导出的设置文件。若要彻底卸载，请先在“其它设置”里开启“禁用时删除全部数据”并保存，再禁用插件。');
    }

    // ---------------------------------------------------------------- 配置面板

    /**
     * 获取插件配置面板
     *
     * @param Form $form 配置面板
     * @return void
     */
    public static function config(Form $form)
    {
        self::handleUpdateRequest();
        self::handleSettingsRequest();
        self::handleContainerRequest();
        self::handleJobRequest();
        self::handleAdminAction();

        $options = Helper::options();
        $defaultRoot = self::defaultStaticRoot();

        // 顶部：关于信息（作者 / 网址 / QQ群 / 版本，始终可见）+ 分类标签栏
        $form->addItem(self::topBar());

        // 维护操作面板（属于“基础设置”标签，放在该标签最上面）
        $form->addItem(self::maintenancePanel());

        // ---- 基础设置 ----
        $rootDescription = _t(
            '绝对路径。默认取 Nginx 站点根目录下的 _static（即 Typecho 目录的上一级）。'
            . '静态文件按 URL 路径镜像存放为 <静态目录>/<文章 URL 路径>/index.html，'
            . '例如 https://example.com/blog/archives/123/ 保存为 <静态目录>/blog/archives/123/index.html。'
            . '修改后需同步修改 Nginx 规则中的 /_static$uri/index.html。'
        );
        if (empty($options->rewrite)) {
            $rootDescription = '<strong style="color:#c00;">' . _t(
                '当前站点未启用“永久链接重写”（URL 中含 index.php），静态页无法被 Nginx 直接命中，插件不会生成静态文件。'
                . '请先在 设置 → 永久链接 中启用重写。'
            ) . '</strong><br>' . $rootDescription;
        }

        $staticRoot = new Text('static_root', null, $defaultRoot, _t('静态文件根目录'), $rootDescription);
        $form->addInput($staticRoot);

        $fetchBase = new Text(
            'fetch_base',
            null,
            rtrim((string) $options->siteUrl, '/'),
            _t('抓取基础地址'),
            _t('插件通过 HTTP 回环请求本站来生成静态页，这里填写能访问到本站的地址。一般保持默认（站点地址）即可。')
        );
        $form->addInput($fetchBase);

        $verifySsl = new Radio(
            'verify_ssl',
            ['1' => _t('校验（默认）'), '0' => _t('不校验')],
            '1',
            _t('HTTPS 证书校验'),
            _t('回环抓取 HTTPS 页面时是否校验服务器证书。证书正常时保持默认；如果抓取日志报 SSL 错误可以设为不校验。')
        );
        $form->addInput($verifySsl);

        $staticLists = new Radio(
            'static_lists',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('首页 / 分类 / 标签页静态化'),
            _t('为首页、每个分类、每个标签生成静态页（包括分页）。发布、修改、删除文章后，会自动重建首页和这篇文章所在的分类、标签页。')
        );
        $form->addInput($staticLists);

        $staticListPages = new Text(
            'static_list_pages',
            null,
            '20',
            _t('每个列表最多生成几页'),
            _t('首页、每个分类、每个标签各自最多生成多少页（默认 20）。更靠后的分页访问量很少，仍然走动态页面，不影响访问。')
        );
        $form->addInput($staticListPages);

        $staticPages = new Radio(
            'static_pages',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('独立页面静态化'),
            _t('为“关于”“友链”等独立页面生成静态页。单篇文章或页面不想静态化时，在编辑器下方“自定义字段”里把“TypechoHub 静态页”设为“不生成”。')
        );
        $form->addInput($staticPages);

        $rebuildNeighbors = new Radio(
            'rebuild_neighbors',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('同时重建相邻文章'),
            _t('发布、修改、删除文章后，顺带重建它前后相邻的两篇文章，让文章底部的“上一篇 / 下一篇”保持正确。')
        );
        $form->addInput($rebuildNeighbors);

        $dailyRebuild = new Radio(
            'daily_rebuild',
            ['0' => _t('关闭（默认）'), '1' => _t('开启')],
            '0',
            _t('每天自动整站重建一次'),
            _t('侧边栏的“最新文章”“热门文章”“最新评论”等内容存在每一个静态页里，单篇更新时不会全部刷新。'
                . '开启后，距离上次整站重建超过 24 小时，会在有人访问后台或动态页面时，在后台自动整站重建一次（不影响访问速度）。文章很多时建议在访问量低的时候手动点“重建全部文章”。')
        );
        $form->addInput($dailyRebuild);

        $noStaticNote = new Layout('ul', ['class' => 'typecho-option jth-lockrow', 'id' => 'typecho-option-item-jth_nostatic_note-0']);
        $noStaticNote->html('<li><label class="typecho-label">' . _t('单篇文章「不生成静态页」') . '</label><div class="jth-pro-line">' . self::proTag(3) . '</div>'
            . '<p class="description">' . _t('收费版在文章编辑器的「自定义字段」里提供「TypechoHub 静态页：不生成」，指定的文章只走动态页面。') . '</p></li>');
        $form->addItem($noStaticNote);

        // ---- SEO ----
        $structuredData = new Radio(
            'structured_data',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('文章页结构化数据（JSON-LD）'),
            _t(
                '生成静态页时在 <head> 中插入 BlogPosting 和 BreadcrumbList 结构化数据（读取主题的缩略图、摘要、SEO 描述、SEO 关键词字段）。'
                . '修改后需点击“重建全部文章”才会应用到已有文章。'
            )
        );
        $form->addInput($structuredData);

        $faqSchema = new Radio(
            'faq_schema',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('FAQ 结构化数据（FAQPage）'),
            _t('文章正文里有二级标题“常见问题”“常见问题解答”或“FAQ”时，把它下面的三级标题当作问题、三级标题之间的内容当作答案，生成 FAQPage 结构化数据；'
                . '遇到下一个二级标题（如“延伸阅读”）即停止。至少 2 组问答才输出。目前只对文章生效。修改后需“重建全部文章”。')
        );
        $form->addInput($faqSchema);

        // ---- SEO：面包屑设置（折叠面板） ----
        $schemaHomeName = new Text(
            'schema_home_name',
            null,
            '首页',
            _t('面包屑第 1 级名称'),
            _t('默认“首页”，对应主站首页。')
        );
        $form->addInput($schemaHomeName);

        $schemaHomeUrl = new Text(
            'schema_home_url',
            null,
            self::siteRootUrl(),
            _t('面包屑第 1 级链接'),
            _t('默认取站点地址去掉 /blog/ 子目录后的主站首页地址。也作为网站（WebSite）的地址。')
        );
        $form->addInput($schemaHomeUrl);

        $schemaBlogName = new Text(
            'schema_blog_name',
            null,
            '博客',
            _t('面包屑第 2 级名称'),
            _t('默认“博客”，对应本博客首页。')
        );
        $form->addInput($schemaBlogName);

        $schemaBlogUrl = new Text(
            'schema_blog_url',
            null,
            rtrim((string) $options->siteUrl, '/') . '/',
            _t('面包屑第 2 级链接'),
            _t('默认站点地址（本博客首页）。')
        );
        $form->addInput($schemaBlogUrl);

        // ---- SEO：网站身份设置（折叠面板） ----
        $schemaIdentity = new Radio(
            'schema_identity',
            [
                'auto' => _t('自动（推荐）'),
                'plugin' => _t('由本插件输出'),
                'off' => _t('不输出'),
            ],
            'auto',
            _t('网站身份（WebSite + 组织 / 个人）输出方式'),
            _t('在博客首页输出 WebSite 和发布者（组织或个人）结构化数据，文章页通过 @id 引用它们。'
                . '自动：博客装在子目录（如 /blog/）时认为主站首页已经输出，本插件不重复输出；博客装在域名根目录时由本插件输出。'
                . '主题或其它插件已经输出了 WebSite 时自动跳过。修改后需“重建全部文章”刷新首页静态页。')
        );
        $form->addInput($schemaIdentity);

        $schemaOrgType = new Radio(
            'schema_org_type',
            ['Organization' => _t('组织 / 品牌（默认）'), 'Person' => _t('个人')],
            'Organization',
            _t('发布者类型'),
            _t('个人博客选“个人”，公司、团队或品牌网站选“组织 / 品牌”。')
        );
        $form->addInput($schemaOrgType);

        $schemaSiteName = new Text(
            'schema_site_name',
            null,
            '',
            _t('网站名称'),
            _t('留空则与下面的发布者名称相同。')
        );
        $form->addInput($schemaSiteName);

        $schemaSiteAlt = new Text(
            'schema_site_alt',
            null,
            '',
            _t('网站备用名称'),
            _t('可留空；例如英文名或简称，多个用英文逗号分隔。')
        );
        $form->addInput($schemaSiteAlt);

        $schemaSiteDesc = new Text(
            'schema_site_desc',
            null,
            '',
            _t('网站简介'),
            _t('可留空；留空则使用站点描述。')
        );
        $form->addInput($schemaSiteDesc);

        $schemaOrgName = new Text(
            'schema_org_name',
            null,
            (string) $options->title,
            _t('发布者名称'),
            _t('组织名、品牌名或个人名字；主站首页已有 Organization 时要与它的名称一字不差。默认使用站点标题。')
        );
        $form->addInput($schemaOrgName);

        $schemaOrgUrl = new Text(
            'schema_org_url',
            null,
            self::siteRootUrl(),
            _t('发布者链接'),
            _t('默认主站首页地址。')
        );
        $form->addInput($schemaOrgUrl);

        $schemaOrgLogo = new Text(
            'schema_org_logo',
            null,
            '',
            _t('发布者 Logo / 头像图片地址'),
            _t('可留空；例如 https://example.com/logo.png。组织输出为 logo，个人输出为头像 image。')
        );
        $form->addInput($schemaOrgLogo);

        $schemaSameAs = new Textarea(
            'schema_same_as',
            null,
            '',
            _t('社交主页链接（sameAs）'),
            _t('可留空；每行一个，例如 GitHub、Telegram 频道、微博、YouTube 主页地址。只接受 http(s) 链接。')
        );
        $form->addInput($schemaSameAs);

        $schemaCustom = new Textarea(
            'schema_custom_jsonld',
            null,
            '',
            _t('高级：自定义网站身份 JSON-LD'),
            _t('可留空。填写后在博客首页输出这里的内容，代替上面自动生成的 WebSite 和发布者数据（输出方式仍按上面的设置）。'
                . '粘贴完整 JSON 即可，带不带 &lt;script type=&quot;application/ld+json&quot;&gt; 外壳都行；JSON 格式不对时不会输出，并在保存时提示。'
                . '注意保持 WebSite 的 @id 为“面包屑第 1 级链接 + #website”、发布者 @id 为“发布者链接 + #organization”（个人为 #person），文章页才能引用上。')
        );
        $form->addInput($schemaCustom);

        // ---- 评论区管理 ----
        $commentSystem = new Radio(
            'comment_system',
            [
                '0' => _t('Typecho 原生评论（默认）'),
                '1' => _t('Garrul 评论系统'),
                '2' => _t('Waline'),
                '3' => _t('Twikoo'),
                '4' => _t('Artalk'),
                '5' => _t('Giscus'),
                '6' => _t('自定义评论代码'),
            ],
            '0',
            _t('文章页评论系统'),
            _t(
                '除“Typecho 原生评论”外，生成静态页时会把主题自带的评论区整体替换为对应评论组件（评论数据保存在对应服务里），动态渲染的文章页也会同步替换。'
                . '修改后需点击“重建全部文章”才会应用到已有文章。'
            )
        );
        $form->addInput($commentSystem);

        $rebuildOnComment = new Radio(
            'rebuild_on_comment',
            ['0' => _t('关闭（默认）'), '1' => _t('开启')],
            '0',
            _t('评论变动时重建静态页'),
            _t(
                '仅在评论系统使用“Typecho 原生评论”时生效。默认关闭。开启后：评论审核通过、删除评论、后台回复或编辑评论时，会自动重建对应文章的静态页；'
                . '待审核和垃圾评论不触发重建。'
            )
        );
        $form->addInput($rebuildOnComment);

        // ---- Garrul ----
        $garrulApi = new Text(
            'garrul_api',
            null,
            '',
            _t('Garrul Worker 地址'),
            _t('例如 https://comments.example.com（填写部署 Garrul 的 Worker 地址，不带结尾斜杠）。仅在评论系统选择“Garrul 评论系统”时生效。')
        );
        $form->addInput($garrulApi);

        $garrulLazy = new Radio(
            'garrul_lazy',
            ['1' => _t('懒加载（默认）'), '0' => _t('立即加载')],
            '1',
            _t('Garrul 评论懒加载'),
            _t(
                '懒加载：访客滚动到评论区附近时才加载 embed.js，减少 Worker 请求；'
                . '立即加载：页面打开即加载（评论区 HTML 更完整，但每次访问都会请求 Worker）。'
            )
        );
        $form->addInput($garrulLazy);

        $garrulSsr = new Radio(
            'garrul_ssr',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('Garrul 静态评论（利于收录）'),
            _t(
                '开启后，生成静态页时插件会向 Garrul 请求一份已审核评论的 HTML 并直接写入页面，'
                . '搜索引擎和 AI 爬虫无需执行 JS 也能读到评论。'
                . '正常访客访问时仍由 Garrul 组件接管显示（embed.js 加载后会替换静态内容）。'
                . '仅在评论系统选择“Garrul 评论系统”时生效；Worker 不可达或超时会跳过，不影响页面生成。'
            )
        );
        $form->addInput($garrulSsr);

        // ---- Waline ----
        $walineServer = new Text(
            'waline_server',
            null,
            '',
            _t('Waline 服务端地址'),
            _t('例如 https://waline.example.workers.dev（Waline 服务端地址，不带结尾斜杠，也不要带 /ui/）。仅在评论系统选择“Waline”时生效。'
                . '推荐用 Waline 官方的“Deploy to Cloudflare Workers”一键部署，部署后先打开 地址/ui/ 注册管理员。')
        );
        $form->addInput($walineServer);

        $walineSsr = new Radio(
            'waline_ssr',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('Waline 静态评论（利于收录）'),
            _t(
                '开启后，生成静态页时插件会读取 Waline 的公开评论接口，把已审核评论写成 HTML 直接放进页面，'
                . '搜索引擎和 AI 爬虫无需执行 JS 也能读到评论；访客打开页面后由 Waline 组件接管显示。'
                . '不需要改 Waline 任何代码。Waline 不可达或超时会自动跳过，不影响页面生成。'
            )
        );
        $form->addInput($walineSsr);

        $walineCdn = new Text(
            'waline_cdn',
            null,
            '',
            _t('Waline 前端资源地址（可选）'),
            _t('留空使用国内镜像 https://registry.npmmirror.com/@waline/client/3/files/dist （加载失败时自动改用 unpkg）。'
                . '也可填自己的地址（目录下需有 waline.js 和 waline.css），不带结尾斜杠。')
        );
        $form->addInput($walineCdn);

        // ---- Twikoo ----
        $twikooEnv = new Text(
            'twikoo_env',
            null,
            '',
            _t('Twikoo 环境地址'),
            _t('例如 https://twikoo.example.com（腾讯云 / 自建 Twikoo 服务地址）。仅在评论系统选择“Twikoo”时生效。')
        );
        $form->addInput($twikooEnv);

        // ---- Artalk ----
        $artalkServer = new Text(
            'artalk_server',
            null,
            '',
            _t('Artalk 服务端地址'),
            _t('例如 https://artalk.example.com（Artalk 后端地址，不带结尾斜杠）。仅在评论系统选择“Artalk”时生效。')
        );
        $form->addInput($artalkServer);

        $artalkSite = new Text(
            'artalk_site',
            null,
            '',
            _t('Artalk 站点名称'),
            _t('可选；Artalk 后端有多个站点时填写站点名称，留空使用默认站点。')
        );
        $form->addInput($artalkSite);

        // ---- Giscus ----
        $giscusRepo = new Text(
            'giscus_repo',
            null,
            '',
            _t('Giscus 仓库'),
            _t('格式：用户名/仓库名，例如 yourname/blog-comments。仓库需为公开仓库并已启用 Discussions。仅在评论系统选择“Giscus”时生效。')
        );
        $form->addInput($giscusRepo);

        $giscusRepoId = new Text(
            'giscus_repo_id',
            null,
            '',
            _t('Giscus 仓库 ID'),
            _t('在 giscus.app 配置页生成后复制，形如 R_kgDO...。')
        );
        $form->addInput($giscusRepoId);

        $giscusCategory = new Text(
            'giscus_category',
            null,
            '',
            _t('Giscus 讨论分类'),
            _t('例如 Announcements（General）。')
        );
        $form->addInput($giscusCategory);

        $giscusCategoryId = new Text(
            'giscus_category_id',
            null,
            '',
            _t('Giscus 讨论分类 ID'),
            _t('形如 DIC_kwDO...。')
        );
        $form->addInput($giscusCategoryId);

        $giscusMapping = new Radio(
            'giscus_mapping',
            [
                'pathname' => _t('路径（pathname，默认）'),
                'url' => _t('完整网址（url）'),
                'title' => _t('标题（title）'),
                'og:title' => _t('og:title'),
            ],
            'pathname',
            _t('Giscus 页面映射'),
            _t('评论线程按文章路径匹配；固定链接变化后已有评论会对应不上，建议保持默认的路径映射。')
        );
        $form->addInput($giscusMapping);

        // ---- 通用懒加载 + 自定义评论代码 ----
        $commentLazy = new Radio(
            'comment_lazy',
            ['1' => _t('懒加载（默认）'), '0' => _t('立即加载')],
            '1',
            _t('评论懒加载（Waline / Twikoo / Artalk / 自定义代码）'),
            _t(
                '懒加载：访客滚动到评论区附近时才加载评论组件和脚本；'
                . '立即加载：页面打开即加载。'
            )
        );
        $form->addInput($commentLazy);

        $commentCustomCode = new Textarea(
            'comment_custom_code',
            null,
            '',
            _t('自定义评论代码'),
            _t(
                '粘贴评论系统官方提供的嵌入代码（HTML 与脚本均可），仅在评论系统选择“自定义评论代码”时生效。'
                . '可用占位符：{{cid}} 文章 ID、{{url}} 文章完整链接、{{path}} 文章路径（如 /blog/archives/123/）、'
                . '{{title}} 文章标题、{{slug}} 稳定标识 post-<cid>（修改文章别名也不变）。'
            )
        );
        $form->addInput($commentCustomCode);

        $commentContainer = new Text(
            'comment_container',
            null,
            '',
            _t('自定义评论容器'),
            _t(
                '可选。主题的评论区不是常见写法、插件没能自动找到时才需要填写：填 #id 或 .class，多个用英文逗号分隔（最多 5 个），'
                . '例如 #comment-box, .my-comments。留空则自动识别常见主题的评论区（#comments、.joe_comment、.comments-area、.post-comments）。'
                . '可先点下方“检测评论容器”确认；修改后需要“重建全部文章”才会作用到已生成的静态页。'
            )
        );
        $commentContainer->addRule([__CLASS__, 'validCommentContainer'], _t('自定义评论容器格式不对：只能填 #名字 或 .名字（字母开头，可含数字、-、_），多个用英文逗号分隔，最多 5 个。'));
        $form->addInput($commentContainer);

        // ---- 其它设置：Cloudflare 缓存清除 ----
        $cfPurge = new Radio(
            'cf_purge',
            ['0' => _t('关闭（默认）'), '1' => _t('开启')],
            '0',
            _t('自动清除 Cloudflare 缓存'),
            _t('静态页更新或删除后，自动清除对应网址在 Cloudflare 的缓存。需要填写下面的区域 ID 和 API 令牌。')
        );
        $form->addInput($cfPurge);

        $cfZone = new Text(
            'cf_zone_id',
            null,
            '',
            _t('Cloudflare 区域 ID（Zone ID）'),
            _t('32 位字母数字，在 Cloudflare 域名“概述”页右侧“API”处。')
        );
        $form->addInput($cfZone);

        // 令牌只写不读：页面上不回显已保存的令牌，留空保存表示不修改
        $hasToken = trim((string) self::settings()->cf_api_token) !== '';
        $cfToken = new class ('cf_api_token', null, '', _t('Cloudflare API 令牌（API Token）'), _t('只需要“区域 → 缓存清除”权限。令牌保存在本站数据库的插件设置里，页面上不会显示。') . ($hasToken ? _t('已保存令牌：留空表示不修改；要删除令牌请填一个减号 -。') : '')) extends Password {
            protected function inputValue($value)
            {
            }
        };
        if ($hasToken) {
            $cfToken->input->setAttribute('placeholder', _t('已保存（留空不修改）'));
        }
        $cfToken->input->setAttribute('autocomplete', 'new-password');
        $form->addInput($cfToken);

        // ---- 其它设置：检查更新 / 卸载 ----
        $updateCheck = new Radio(
            'update_check',
            ['1' => _t('开启（默认）'), '0' => _t('关闭')],
            '1',
            _t('自动检查新版本'),
            _t('打开本设置页时，在浏览器后台检查 GitHub 上是否有新版本（每天最多一次，失败 6 小时后再试），不影响页面打开速度，前台访客不会触发。'
                . '只访问 GitHub 的公开接口，请求里只带插件版本号，不发送网站地址等信息。关闭后仍可点顶部“立即检查更新”手动检查。')
        );
        $form->addInput($updateCheck);

        $noticeEnable = new Radio(
            'notice_enable',
            ['1' => _t('显示（默认）'), '0' => _t('不显示')],
            '1',
            _t('显示普通公告和活动通知'),
            _t('随版本检查一起获取，只显示在本设置页顶部，每条都可以关闭或忽略。重要安全公告（插件安全漏洞等）始终显示，确认后收起为一行。')
        );
        $noticeEnable->setAttribute('style', 'display:none');
        $form->addInput($noticeEnable);

        $uninstallPurge = new Radio(
            'uninstall_purge',
            ['0' => _t('关闭（默认）：禁用时保留数据'), '1' => _t('开启：禁用时删除全部数据')],
            '0',
            _t('禁用插件时删除全部数据'),
            _t('关闭时：禁用插件会保留静态文件；插件设置会被 Typecho 清除，需要时先“导出设置”，重新启用后再导入。'
                . '开启并保存后再禁用插件：删除插件生成的全部静态文件、运行记录和插件设置（只删除插件自己记录生成的文件，不会动目录里的其它文件），已开启 Cloudflare 清除时一并清除缓存。删除后无法恢复。')
        );
        $form->addInput($uninstallPurge);

        // ---- 表单尾部：Nginx 伪静态规则（归入基础设置）、其它设置占位、标签切换脚本 ----
        $form->addItem(self::envPanel());
        $form->addItem(self::nginxRulesBox());
        $form->addItem(self::otherSettingsNote());
        $form->addItem(self::commentContainerTool());
        $form->addItem(self::upgradePanel());
        self::lockInputs($form, ['cf_purge' => 1, 'cf_zone_id' => 1, 'cf_api_token' => 1, 'static_pages' => 2, 'schema_identity' => 2, 'schema_org_type' => 2, 'schema_site_name' => 2, 'schema_site_alt' => 2, 'schema_site_desc' => 2, 'schema_same_as' => 2, 'schema_custom_jsonld' => 2, 'faq_schema' => 4, 'garrul_api' => 5, 'garrul_lazy' => 5, 'garrul_ssr' => 5, 'waline_server' => 5, 'waline_ssr' => 5, 'waline_cdn' => 5, 'twikoo_env' => 5, 'artalk_server' => 5, 'artalk_site' => 5, 'giscus_repo' => 5, 'giscus_repo_id' => 5, 'giscus_category' => 5, 'giscus_category_id' => 5, 'giscus_mapping' => 5, 'comment_lazy' => 5, 'comment_custom_code' => 5, 'comment_container' => 5, 'static_lists' => 99, 'static_list_pages' => 99, 'daily_rebuild' => 99, 'comment_system' => 5]);
        $form->addItem(self::tabsScript());
    }

    /**
     * 保存插件设置：Cloudflare 令牌留空时保留原值，填“-”时删除
     *
     * @param array $settings
     * @param bool $isInit
     * @return void
     */
    public static function configHandle(array $settings, bool $isInit)
    {
        $defaults = self::settingDefaults();
        foreach (['cf_purge' => 1, 'cf_zone_id' => 1, 'cf_api_token' => 1, 'static_pages' => 2, 'schema_identity' => 2, 'schema_org_type' => 2, 'schema_site_name' => 2, 'schema_site_alt' => 2, 'schema_site_desc' => 2, 'schema_same_as' => 2, 'schema_custom_jsonld' => 2, 'faq_schema' => 4, 'garrul_api' => 5, 'garrul_lazy' => 5, 'garrul_ssr' => 5, 'waline_server' => 5, 'waline_ssr' => 5, 'waline_cdn' => 5, 'twikoo_env' => 5, 'artalk_server' => 5, 'artalk_site' => 5, 'giscus_repo' => 5, 'giscus_repo_id' => 5, 'giscus_category' => 5, 'giscus_category_id' => 5, 'giscus_mapping' => 5, 'comment_lazy' => 5, 'comment_custom_code' => 5, 'comment_container' => 5, 'static_lists' => 99, 'static_list_pages' => 99, 'daily_rebuild' => 99, 'comment_system' => 5] as $k => $stage) {
            if (array_key_exists($k, $settings)) {
                $settings[$k] = $defaults[$k] ?? '';
            }
        }
        if ($isInit) {
            \Widget\Plugins\Edit::configPlugin(self::pluginName(), $settings);
            return;
        }
        if (array_key_exists('cf_api_token', $settings)) {
            $token = trim((string) $settings['cf_api_token']);
            if ($token === '-') {
                $settings['cf_api_token'] = '';
            } elseif ($token === '') {
                $old = '';
                try {
                    $old = (string) (Helper::options()->plugin(self::pluginName())->cf_api_token ?? '');
                } catch (\Throwable $e) {
                    $old = '';
                }
                $settings['cf_api_token'] = $old;
            } else {
                $settings['cf_api_token'] = $token;
            }
        }
        \Widget\Plugins\Edit::configPlugin(self::pluginName(), $settings);
    }

    /**
     * 个人用户的配置面板
     *
     * @param Form $form
     * @return void
     */
    public static function personalConfig(Form $form)
    {
    }

    /**
     * 生成设置页顶部的维护操作面板（“设置插件”标题下方、保存设置同级的表单顶部）
     *
     * 面板包含：插件作者与网址、文章/已生成/失败三项统计、最近一次重建结果，
     * 以及三个带安全 token 的操作按钮（“清空全部静态文件”为危险操作，红色并弹出确认框）。
     *
     * @return Layout
     */
    private static function maintenancePanel(): Layout
    {
        $security = Security::alloc();
        $admin = (string) Helper::options()->adminUrl;
        $link = function (string $action) use ($security, $admin): string {
            $url = Common::url('options-plugin.php?config=' . self::pluginName() . '&jtsr_action=' . $action, $admin);
            return htmlspecialchars($security->getTokenUrl($url), ENT_QUOTES, 'UTF-8');
        };
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };

        $stats = self::buildStats();
        $total = (int) $stats['total'];
        $eligible = (int) $stats['eligible'];
        $generated = (int) $stats['generated'];
        $failed = (int) $stats['failed'];
        $failClass = $failed > 0 ? ' is-bad' : ' is-good';

        $confirm = htmlspecialchars(
            _t('确定要清空全部静态文件吗？清空后文章页将暂时回退为动态输出，需要重新“重建全部文章”才会恢复。'),
            ENT_QUOTES,
            'UTF-8'
        );

        $iconRebuild = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17.65 6.35A7.95 7.95 0 0 0 12 4a8 8 0 1 0 7.73 10h-2.08A6 6 0 1 1 12 6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z"/></svg>';
        $iconStale = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16zm.5-13H11v6l5.25 3.15.75-1.23-4.5-2.67V7h-1.5z"/></svg>';
        $iconTrash = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg>';

        // 说明 / 最近一次重建结果
        $note = _t('修改下方设置后请先点击“保存设置”，再执行重建。清空操作会删除全部已生成的静态页，请谨慎操作。');
        $lastRun = $stats['last_run'];
        if (is_array($lastRun)) {
            $actionLabels = [
                'rebuild_all' => _t('重建全部文章'),
                'rebuild_stale' => _t('仅重建缺失或已过期的'),
                'auto_daily' => _t('每日自动整站重建'),
                'clear_all' => _t('清空全部静态文件'),
            ];
            $actionKey = (string) ($lastRun['action'] ?? '');
            $actionLabel = $actionLabels[$actionKey] ?? $actionKey;
            $when = !empty($lastRun['time']) ? (new \Typecho\Date((int) $lastRun['time']))->format('Y-m-d H:i') : '';
            if ($actionKey === 'clear_all') {
                $note = _t('最近一次操作：%s（%s），共删除 %d 个静态文件。', $actionLabel, $when, (int) ($lastRun['deleted'] ?? 0));
            } else {
                $note = _t(
                    '最近一次重建：%s（%s）— 成功 %d 篇，失败 %d 篇，跳过 %d 篇。',
                    $when,
                    $actionLabel,
                    (int) ($lastRun['ok'] ?? 0),
                    (int) ($lastRun['fail'] ?? 0),
                    (int) ($lastRun['skipped'] ?? 0)
                );
                if (isset($lastRun['list_ok']) && ((int) $lastRun['list_ok'] > 0 || (int) ($lastRun['list_fail'] ?? 0) > 0)) {
                    $note .= _t('列表页成功 %d 个，失败 %d 个。', (int) $lastRun['list_ok'], (int) ($lastRun['list_fail'] ?? 0));
                }
            }
        }

        // 失败文章列表（鼠标悬停看原因）
        $failedHtml = '';
        if ($failed > 0) {
            $names = [];
            foreach ($stats['failedList'] as $cid => $info) {
                $title = (string) ($info['title'] ?? '');
                if ($title === '') {
                    $title = '#' . (int) $cid;
                }
                $names[] = '<span class="jtsr-fail-item" title="' . $esc((string) ($info['reason'] ?? '')) . '">' . $esc($title) . '</span>';
            }
            if (count($names) > 8) {
                $names = array_slice($names, 0, 8);
                $names[] = '…';
            }
            $failedHtml = '<div class="jtsr-fails"><strong>' . _t('失败文章') . '：</strong>' . implode('、', $names)
                . '<span class="jtsr-fails-tip">' . _t('（鼠标悬停查看原因；详细日志见 PHP 错误日志，关键字 TypechoHub）') . '</span></div>';
        }

        $css = '.jtsr-wrap{margin:0 0 24px;padding:0;background:#fff;border:1px solid #e2e9ee;border-radius:12px;box-shadow:0 4px 16px rgba(31,58,79,.07);overflow:hidden;font-size:13px;color:#3b4a54;line-height:1.5;}'
            . '.jtsr-wrap *{box-sizing:border-box;}'
            . '.jtsr-head{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px 16px;padding:14px 20px;background:linear-gradient(135deg,#f3f8fb 0%,#e9f1f6 100%);border-bottom:1px solid #e4edf2;}'
            . '.jtsr-title{font-size:15px;font-weight:700;color:#243746;letter-spacing:.5px;}'
            . '.jtsr-meta{font-size:12px;color:#7a8a96;}'
            . '.jtsr-meta a{color:#3c7290;text-decoration:none;font-weight:600;}'
            . '.jtsr-meta a:hover{text-decoration:underline;color:#2d5a73;}'
            . '.jtsr-sep{margin:0 8px;color:#b9c7d1;}'
            . '.jtsr-stats{display:flex;flex-wrap:wrap;gap:12px;padding:16px 20px 6px;}'
            . '.jtsr-stat{flex:1 1 130px;min-width:110px;padding:12px 14px;border-radius:10px;background:#f7fafc;border:1px solid #edf2f5;}'
            . '.jtsr-num{font-size:26px;font-weight:700;line-height:1.15;color:#2d4a5c;font-variant-numeric:tabular-nums;}'
            . '.jtsr-label{margin-top:2px;font-size:13px;font-weight:600;color:#3f5866;}'
            . '.jtsr-hint{margin-top:2px;font-size:11px;color:#93a4b0;}'
            . '.jtsr-stat-ok .jtsr-num{color:#2e8b57;}'
            . '.jtsr-stat-fail.is-good .jtsr-num{color:#2e8b57;}'
            . '.jtsr-stat-fail.is-bad{background:#fdf4f3;border-color:#f3d2cf;}'
            . '.jtsr-stat-fail.is-bad .jtsr-num{color:#c0392b;}'
            . '.jtsr-fails{padding:4px 20px 0;font-size:12px;color:#a94442;line-height:1.7;word-break:break-all;}'
            . '.jtsr-fails-tip{color:#93a4b0;font-weight:400;}'
            . '.jtsr-fail-item{border-bottom:1px dashed #d9a7a3;cursor:help;}'
            . '.jtsr-note{padding:8px 20px 0;font-size:12px;color:#7a8a96;line-height:1.7;}'
            . '.jtsr-actions{display:flex;flex-wrap:wrap;gap:10px;padding:14px 20px 18px;}'
            . '.jtsr-wrap a.jtsr-btn{display:inline-flex;align-items:center;gap:6px;height:36px;padding:0 16px;border-radius:8px;font-size:13px;font-weight:600;line-height:1;text-decoration:none;border:1px solid transparent;cursor:pointer;transition:transform .18s ease,box-shadow .18s ease,background .18s ease;box-shadow:0 1px 2px rgba(31,58,79,.10);white-space:nowrap;}'
            . '.jtsr-wrap a.jtsr-btn:hover{text-decoration:none;transform:translateY(-1px);box-shadow:0 5px 14px rgba(31,58,79,.18);}'
            . '.jtsr-wrap a.jtsr-btn:active{transform:translateY(0);box-shadow:0 1px 2px rgba(31,58,79,.12);}'
            . '.jtsr-wrap a.jtsr-btn svg{width:15px;height:15px;flex:none;fill:currentColor;}'
            . '.jtsr-wrap a.jtsr-btn-primary{background:linear-gradient(135deg,#4f95b8 0%,#3a7492 100%);color:#fff;}'
            . '.jtsr-wrap a.jtsr-btn-primary:hover{background:linear-gradient(135deg,#4a8cae 0%,#2f6480 100%);color:#fff;}'
            . '.jtsr-wrap a.jtsr-btn-secondary{background:#fff;color:#3f5866;border-color:#cfdbe3;}'
            . '.jtsr-wrap a.jtsr-btn-secondary:hover{background:#f1f7fa;border-color:#9dbccd;color:#2d4a5c;}'
            . '.jtsr-wrap a.jtsr-btn-danger{background:linear-gradient(135deg,#db5a55 0%,#b73a36 100%);color:#fff;}'
            . '.jtsr-wrap a.jtsr-btn-danger:hover{background:linear-gradient(135deg,#d24c46 0%,#a22f2b 100%);color:#fff;}'
            . '.jtsr-wrap a.jtsr-btn-danger:focus{outline:none;box-shadow:0 0 0 3px rgba(219,90,85,.25);}'
            . '.jtsr-prog{display:none;margin:0 20px 16px;padding:12px 14px;border:1px solid #dbe8f0;border-radius:10px;background:#f7fbfd;}'
            . '.jtsr-prog.is-on{display:block;}'
            . '.jtsr-prog-top{display:flex;justify-content:space-between;gap:10px;font-size:13px;font-weight:600;color:#2d4a5c;margin-bottom:8px;}'
            . '.jtsr-prog-bar{height:10px;border-radius:6px;background:#e3edf3;overflow:hidden;}'
            . '.jtsr-prog-fill{height:100%;width:0;background:linear-gradient(90deg,#4f95b8,#2e8b57);transition:width .3s ease;}'
            . '.jtsr-prog-msg{margin-top:8px;font-size:12px;color:#5b6e7b;line-height:1.7;word-break:break-all;}'
            . '.jtsr-prog-msg b{color:#a2281c;}'
            . '.jtsr-prog .jtsr-prog-cancel{appearance:none;border:1px solid #cfdbe3;background:#fff;border-radius:6px;font-size:12px;padding:2px 10px;cursor:pointer;color:#5b6e7b;}'
            . '.jtsr-logbox{margin:0 20px 18px;font-size:12px;color:#3b4a54;}'
            . '.jtsr-logbox summary{cursor:pointer;font-weight:600;color:#3c7290;padding:4px 0;}'
            . '.jtsr-log{width:100%;border-collapse:collapse;margin-top:6px;}'
            . '.jtsr-log th,.jtsr-log td{padding:6px 8px;border-top:1px solid #eef3f6;text-align:left;vertical-align:top;}'
            . '.jtsr-log th{color:#5b6e7b;font-weight:600;background:#f7fafc;}'
            . '.jtsr-log tr.is-bad td{background:#fdf6f5;}'
            . '.jtsr-log b{color:#a2281c;}'
            . '.jtsr-log-err td{color:#a94442;font-size:11px;background:#fffaf9;border-top:none;word-break:break-all;}'
            . '.jtsr-log-empty{padding:6px 0;color:#93a4b0;}'
            . '@media(max-width:600px){.jtsr-prog,.jtsr-logbox{margin-left:14px;margin-right:14px;}.jtsr-log th:nth-child(5),.jtsr-log td:nth-child(5){display:none;}}'
            . '@media(max-width:600px){.jtsr-stats{gap:8px;padding:12px 14px 4px;}.jtsr-head,.jtsr-note,.jtsr-actions,.jtsr-fails{padding-left:14px;padding-right:14px;}.jtsr-wrap a.jtsr-btn{flex:1 1 100%;justify-content:center;}}';

        $js = '(function(){try{var h=document.querySelector(".typecho-page-title h2");if(!h){return;}var t=(h.textContent||"").replace(/^\\s+|\\s+$/g,"");if(t.indexOf("设置插件")===0&&t!=="设置插件"){h.textContent="设置插件";}}catch(e){}})();';

        $html = '<style>' . $css . '</style>'
            . '<div class="jtsr-wrap">'
            . '<div class="jtsr-head">'
            . '<div class="jtsr-title">' . _t('维护操作') . '</div>'
            . '</div>'
            . '<div class="jtsr-stats">'
            . '<div class="jtsr-stat jtsr-stat-total"><div class="jtsr-num">' . $total . '</div><div class="jtsr-label">' . _t('文章总数') . '</div><div class="jtsr-hint">' . _t('已发布文章') . '</div></div>'
            . '<div class="jtsr-stat jtsr-stat-ok"><div class="jtsr-num">' . $generated . '</div><div class="jtsr-label">' . _t('已生成静态') . '</div><div class="jtsr-hint">' . _t('可静态化 %d 篇', $eligible) . '</div></div>'
            . '<div class="jtsr-stat jtsr-stat-fail' . $failClass . '"><div class="jtsr-num">' . $failed . '</div><div class="jtsr-label">' . _t('失败') . '</div><div class="jtsr-hint">' . _t('最近重建失败的文章') . '</div></div>'
            . '</div>'
            . $failedHtml
            . '<div class="jtsr-note">' . $esc($note) . '</div>'
            . '<div class="jtsr-actions">'
            . '<a class="jtsr-btn jtsr-btn-primary" data-jtsr-job="rebuild_all" href="' . $link('rebuild_all') . '">' . $iconRebuild . _t('重建全部文章') . '</a>'
            . '<a class="jtsr-btn jtsr-btn-secondary" data-jtsr-job="rebuild_stale" href="' . $link('rebuild_stale') . '" title="' . $esc(_t('只重建静态文件丢失、或文章修改时间/永久链接已变化的文章，其余已是最新的文章会跳过。')) . '">' . $iconStale . _t('仅重建缺失或已过期的') . '</a>'
            . '<a class="jtsr-btn jtsr-btn-danger" href="' . $link('clear_all') . '" onclick="return confirm(\'' . $confirm . '\');">' . $iconTrash . _t('清空全部静态文件') . '</a>'
            . '</div>'
            . self::progressHtml()
            . '<details class="jtsr-logbox"><summary>' . _t('重建日志（最近 10 次）') . '</summary>' . self::runLogHtml() . '</details>'
            . '</div>'
            . '<script>' . $js . '</script>'
            . '<script>' . self::progressScript() . '</script>';

        $panel = new Layout('div', [
            'class' => 'jtsr-maintenance-wrap',
            'data-jth-pane-target' => 'basic',
            'data-jth-pane-first' => '1',
        ]);
        $panel->html($html);
        return $panel;
    }

    /**
     * 设置页顶部：关于信息（作者 / 网址 / QQ群 / 版本，始终可见）与分类标签栏
     *
     * @return Layout
     */
    private static function topBar(): Layout
    {
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $author = 'OldLeo';
        $homepage = 'https://oldleo.com/typechohub/';
        $version = 'V' . self::VERSION;
        [$updBtn, $updBox, $updJs] = self::updateUi();

        $css = '.jth-top{margin:0 0 14px;}'
            . '.jth-about{display:flex;flex-wrap:wrap;align-items:center;gap:2px 0;padding:10px 14px;margin:0 0 12px;background:#f3f8fb;border:1px solid #dbe8f0;border-radius:8px;font-size:12px;color:#5b6e7b;line-height:1.8;}'
            . '.jth-about-title{font-size:14px;font-weight:700;color:#243746;margin-right:8px;}'
            . '.jth-about a{color:#3c7290;text-decoration:none;font-weight:600;}'
            . '.jth-about a:hover{text-decoration:underline;color:#2d5a73;}'
            . '.jth-sep{margin:0 8px;color:#b9c7d1;}'
            . '.jth-free-badge{display:inline-block;margin-left:6px;padding:0 8px;border-radius:10px;background:#2f9e5b;color:#fff;font-size:11px;line-height:1.8;font-weight:600;vertical-align:1px;}.jth-buy-btn{display:inline-block;margin-left:10px;padding:1px 10px;border-radius:4px;background:#e8792e;color:#fff!important;font-size:12px;font-weight:600;text-decoration:none!important;line-height:1.8;}.jth-buy-btn:hover{background:#cf6420;}.jth-star{margin:0 0 12px;padding:8px 14px;border:1px solid #f0dca0;background:#fffbea;border-radius:8px;font-size:13px;color:#6b5414;line-height:1.8;}.jth-lockrow .typecho-label,.jth-lockrow>li>span,.jth-lockrow input,.jth-lockrow textarea,.jth-lockrow .description{opacity:.5;}.jth-pro-line{margin:2px 0 6px;}.jth-pro-tag{font-size:12px;color:#a0581b;font-weight:600;}.jth-pro-tag a{color:#d0661f;}.jth-up{padding:14px 16px;margin:0 0 12px;background:#f8fafb;border:1px solid #dbe8f0;border-radius:8px;font-size:13px;line-height:1.8;color:#3d4f5c;}.jth-up h4{margin:0 0 8px;font-size:14px;}.jth-up table{border-collapse:collapse;width:100%;max-width:720px;margin:6px 0 12px;background:#fff;}.jth-up th,.jth-up td{border:1px solid #e2e9ee;padding:5px 10px;text-align:left;}.jth-up th{background:#f1f6f9;}.jth-up td.c,.jth-up th.c{text-align:center;width:90px;}.jth-up .yes{color:#22633a;font-weight:700;}.jth-up .no{color:#b0b8be;}.jth-up ol{margin:4px 0 0;padding-left:20px;}'
            . '.jth-tabs{display:flex;flex-wrap:wrap;gap:4px;border-bottom:2px solid #d7e3ea;margin:0;padding:0;}'
            . '.jth-tab{appearance:none;-webkit-appearance:none;background:transparent;border:1px solid transparent;border-bottom:none;border-radius:8px 8px 0 0;padding:9px 18px;font-size:14px;font-weight:600;color:#5b6e7b;cursor:pointer;margin-bottom:-2px;line-height:1.4;box-shadow:none;}'
            . '.jth-tab:hover{color:#2d5a73;background:#f3f8fb;}'
            . '.jth-tab.is-active{background:#fff;border-color:#d7e3ea;border-bottom:2px solid #fff;color:#2d4a5c;}'
            . '.jth-panes{min-height:60px;}'
            . '.jth-pane{display:none;padding-top:6px;}'
            . '.jth-pane.is-active{display:block;}'
            . '@media(max-width:600px){.jth-tab{flex:1 1 auto;padding:8px 10px;font-size:13px;text-align:center;}}'
            . '.jth-upd-wrap{margin-left:10px;display:inline-flex;align-items:center;gap:6px;}'
            . '.jth-upd-btn{appearance:none;background:#fff;border:1px solid #c9d9e3;border-radius:4px;padding:1px 8px;font-size:12px;color:#3c7290;cursor:pointer;line-height:1.7;}'
            . '.jth-upd-btn:hover{background:#eef5f9;}.jth-upd-btn:disabled{opacity:.6;cursor:wait;}'
            . '.jth-upd-msg{margin:6px 0 0;font-size:13px;}.jth-upd-msg.is-ok{color:#22633a;font-weight:600;}.jth-upd-msg.is-bad{color:#9b2c2c;}'
            . '.jth-upd-dot{background:#d9534f;color:#fff;border-radius:10px;padding:0 7px;font-size:11px;line-height:1.7;}'
            . '.jth-upd{margin:0 0 12px;padding:12px 14px;border:1px solid #f0c36d;background:#fff8e6;border-radius:8px;font-size:13px;line-height:1.8;color:#5c4a1e;overflow-wrap:anywhere;}'
            . '.jth-upd.is-ok{border-color:#bfe3c8;background:#eef9f1;color:#22633a;}.jth-upd.is-muted{border-color:#e1e6ea;background:#f6f8f9;color:#5b6e7b;}'
            . '.jth-upd-head{display:flex;flex-wrap:wrap;gap:4px 12px;align-items:baseline;}.jth-upd-head strong{font-size:14px;color:#3d2f0a;}'
            . '.jth-upd-date,.jth-upd-cur{font-size:12px;color:#8a7442;}'
            . '.jth-upd-log{margin:6px 0;padding:8px 10px;background:rgba(255,255,255,.6);border-radius:6px;max-height:180px;overflow:auto;}'
            . '.jth-upd-act{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:6px;}.jth-upd-tip{font-size:12px;color:#8a7442;}'
            . '.jth-ntc{position:relative;margin:0 0 12px;padding:10px 14px;border:1px solid #cfe0ea;background:#f4f9fc;border-radius:8px;font-size:13px;line-height:1.8;color:#34505f;overflow-wrap:anywhere;}'
            . '.jth-ntc.is-promo{border-color:#d9cdf0;background:#f7f3fd;color:#4a3d66;}'
            . '.jth-ntc.is-security{border:2px solid #c9302c;background:#fdecea;color:#6b1a17;}'
            . '.jth-ntc.is-security .jth-ntc-head strong{font-size:15px;color:#8e1c18;}'
            . '.jth-ntc.is-acked{border-width:1px;padding:6px 12px;}.jth-ntc.is-acked>summary{cursor:pointer;font-weight:600;color:#8e1c18;}'
            . '.jth-ntc-head{display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding-right:44px;}'
            . '.jth-ntc-tag{display:inline-block;padding:0 7px;border-radius:10px;font-size:11px;line-height:1.8;background:#467b96;color:#fff;margin-right:6px;}'
            . '.jth-ntc.is-promo .jth-ntc-tag{background:#7a5bb5;}.jth-ntc.is-security .jth-ntc-tag{background:#c9302c;}'
            . '.jth-ntc-text{margin:4px 0;}.jth-ntc-act{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:6px;}'
            . '.jth-ntc-x{position:absolute;top:6px;right:8px;appearance:none;background:transparent;border:0;color:#6b7c88;cursor:pointer;font-size:13px;line-height:1.6;padding:2px 6px;border-radius:4px;}'
            . '.jth-ntc-x:hover{background:rgba(0,0,0,.06);color:#2d4a5c;}.jth-ntc-x:focus-visible{outline:2px solid #467b96;}';

        $html = '<style>' . $css . '</style>'
            . '<div class="jth-top">'
            . '<div class="jth-about">'
            . '<span class="jth-about-title">TypechoHub<span class="jth-free-badge">' . _t('免费版') . '</span></span>'
            . '<span>' . _t('作者') . '：<a href="' . $esc($homepage) . '" target="_blank" rel="noopener">' . $esc($author) . '</a></span>'
            . '<span class="jth-sep">·</span>'
            . '<span>' . _t('网址') . '：<a href="' . $esc($homepage) . '" target="_blank" rel="noopener">' . $esc($homepage) . '</a></span>'
            . '<span class="jth-sep">·</span>'
            . '<span>' . _t('问题反馈') . '：<a href="https://github.com/hotbob011/TypechoHub/issues" target="_blank" rel="noopener">GitHub Issues</a></span>'
            . '<span class="jth-sep">·</span>'
            . '<span>' . _t('交流咨询') . '：QQ群 138132604</span>'
            . '<span class="jth-sep">·</span>'
            . '<span>' . _t('版本') . '：' . $esc($version) . ' ' . _t('免费版') . '</span>'
            . '<a class="jth-buy-btn" href="https://oldleo.com/typechohub/" target="_blank" rel="noopener">' . _t('升级收费版') . '</a>'
            . '<span class="jth-upd-wrap">' . $updBtn . '</span>'
            . '</div>'
            . $updBox
            . '<div class="jth-tabs" role="tablist">'
            . '<button type="button" class="jth-tab is-active" data-jth-tab="basic" role="tab">' . _t('基础设置') . '</button>'
            . '<button type="button" class="jth-tab" data-jth-tab="seo" role="tab">' . _t('SEO') . '</button>'
            . '<button type="button" class="jth-tab" data-jth-tab="comments" role="tab">' . _t('评论区管理') . '</button>'
            . '<button type="button" class="jth-tab" data-jth-tab="env" role="tab">' . _t('环境检测') . '</button>'
            . '<button type="button" class="jth-tab" data-jth-tab="other" role="tab">' . _t('其它设置') . '</button>'
            . '<button type="button" class="jth-tab" data-jth-tab="license" role="tab">' . _t('升级收费版') . '</button>'
            . '</div>'
            . '</div>' . $updJs;

        $top = new Layout('div', ['class' => 'jth-top-wrap']);
        $top->html($html);
        return $top;
    }

    /**
     * 基础设置里的 Nginx 伪静态规则（按当前站点地址、静态目录与登录 Cookie 名自动生成，带复制按钮）
     *
     * @return Layout
     */
    private static function nginxRulesBox(): Layout
    {
        $info = self::buildNginxRules();
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };

        $warnings = '';
        foreach ($info['notes'] as $note) {
            $warnings .= '<div class="jth-rules-warn">' . $esc($note) . '</div>';
        }

        $css = '.jth-rules{margin:0 0 18px;border:1px solid #e2e9ee;border-radius:8px;background:#fff;overflow:hidden;font-size:13px;color:#3b4a54;}'
            . '.jth-rules-head{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;padding:10px 14px;background:#f3f8fb;border-bottom:1px solid #e4edf2;}'
            . '.jth-rules-title{font-size:14px;font-weight:700;color:#243746;}'
            . '.jth-copy-btn{appearance:none;-webkit-appearance:none;display:inline-flex;align-items:center;height:30px;padding:0 12px;border-radius:6px;border:1px solid #cfdbe3;background:#fff;color:#3f5866;font-size:12px;font-weight:600;cursor:pointer;box-shadow:0 1px 2px rgba(31,58,79,.08);}'
            . '.jth-copy-btn:hover{background:#f1f7fa;border-color:#9dbccd;color:#2d4a5c;}'
            . '.jth-rules pre{margin:0;padding:12px 14px;font:12px/1.65 Consolas,Menlo,Monaco,"Courier New",monospace;white-space:pre;overflow-x:auto;color:#33454f;background:#fbfdfe;}'
            . '.jth-rules-note{padding:8px 14px;font-size:12px;color:#7a8a96;line-height:1.7;border-top:1px solid #eef3f6;}'
            . '.jth-rules-warn{padding:8px 14px;font-size:12px;color:#a94442;background:#fdf4f3;border-top:1px solid #f3d2cf;line-height:1.7;}';

        $js = '(function(){var b=document.querySelector(".jth-copy-btn[data-jth-copy]");if(!b){return;}'
            . 'function done(ok){b.textContent=ok?"已复制":"复制失败，请手动选择";setTimeout(function(){b.textContent="复制规则";},1800);}'
            . 'function fallback(t){try{var ta=document.createElement("textarea");ta.value=t;ta.style.position="fixed";ta.style.top="-1000px";document.body.appendChild(ta);ta.focus();ta.select();var ok=document.execCommand("copy");document.body.removeChild(ta);return ok;}catch(e){return false;}}'
            . 'b.addEventListener("click",function(){var pre=document.getElementById(b.getAttribute("data-jth-copy"));var txt=pre?pre.textContent:"";'
            . 'if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(txt).then(function(){done(true);},function(){done(fallback(txt));});}else{done(fallback(txt));}});})();';

        $html = '<style>' . $css . '</style>'
            . '<div class="jth-rules">'
            . '<div class="jth-rules-head">'
            . '<div class="jth-rules-title">' . _t('Nginx 伪静态规则') . '</div>'
            . '<button type="button" class="jth-copy-btn" data-jth-copy="jth-nginx-rules">' . _t('复制规则') . '</button>'
            . '</div>'
            . $warnings
            . '<pre id="jth-nginx-rules"><code>' . htmlspecialchars($info['rules'], ENT_NOQUOTES, 'UTF-8') . '</code></pre>'
            . '<div class="jth-rules-note">' . _t('把上面的规则整段复制到 Nginx 站点配置的伪静态中保存。规则已按当前站点地址和静态文件根目录自动生成，通常无需修改。') . '<br><strong>' . _t('宝塔面板：') . '</strong>' . _t('网站 → 找到本站点 → 设置 → 伪静态 → 先清空框里原有内容（包括之前选过的 typecho 预设）→ 粘贴 → 保存。保存后宝塔会自动重载 Nginx，再到“环境检测”标签点“开始检测”确认生效。') . '</div>'
            . '</div>'
            . '<script>' . $js . '</script>';

        $box = new Layout('div', ['class' => 'jth-rules-wrap', 'data-jth-pane-target' => 'basic']);
        $box->html($html);
        return $box;
    }

    /**
     * 按当前站点配置生成 Nginx 伪静态规则文本
     *
     * @return array{rules:string,notes:array<int,string>}
     */
    private static function buildNginxRules(): array
    {
        $options = Helper::options();
        $siteUrl = (string) $options->siteUrl;
        $paths = self::staticUrlInfo();
        $location = $paths['location'];
        $urlBase = $paths['urlBase'];
        $staticUrl = $paths['staticUrl'];
        $notes = $paths['notes'];
        $fallbackRewrite = $urlBase === ''
            ? 'rewrite ^/(.*)$ /index.php/$1 last;'
            : 'rewrite ^' . $urlBase . '/(.*)$ ' . $urlBase . '/index.php/$1 last;';

        $rules = "location {$location} {\n"
            . "    # ---- 1) 静态页优先（文章、独立页面、首页 / 分类 / 标签列表）----\n"
            . "    # 仅当：无查询串且不是后台登录状态时，才尝试 <站点根目录>{$staticUrl}<请求路径>/index.html\n"
            . "    set \$jtsr_static \"\";\n"
            . "    if (\$args = \"\") {\n"
            . "        set \$jtsr_static \"{$staticUrl}\$uri/index.html\";\n"
            . "    }\n"
            . "    # 登录用户（后台管理员）走动态页，编辑文章后立即看到最新内容。\n"
            . "    # 不需要这个行为时，删掉下面 4 行即可。\n"
            . "    # 匹配任意前缀的 Typecho 登录 Cookie（<md5>__typecho_uid），http / https、子目录都不受影响。\n"
            . "    if (\$http_cookie ~* \"__typecho_uid=\") {\n"
            . "        set \$jtsr_static \"\";\n"
            . "    }\n"
            . "    if (-f \$document_root\$jtsr_static) {\n"
            . "        rewrite ^ \$jtsr_static last;\n"
            . "    }\n"
            . "\n"
            . "    # ---- 2) Typecho 标准伪静态（兜底，未命中静态文件时走动态）----\n"
            . "    if (!-e \$request_filename) {\n"
            . "        {$fallbackRewrite}\n"
            . "    }\n"
            . "}\n"
            . "\n"
            . "# ---- 3) 静态文件目录 ----\n"
            . "# internal：只允许上面 rewrite 的内部跳转访问；\n"
            . "# 直接在浏览器访问 {$staticUrl}/...（包括 .manifest.json、.jtsr.lock）一律 404。\n"
            . "# expires -1：不让浏览器/代理长期缓存，文章重建后访客立即看到新内容。\n"
            . "location ^~ {$staticUrl}/ {\n"
            . "    internal;\n"
            . "    expires -1;\n"
            . "}\n";

        return ['rules' => $rules, 'notes' => $notes];
    }

    /**
     * 登录 Cookie 的真实名字（Typecho 1.2+ 带 md5(rootUrl) 前缀）
     *
     * @return string
     */
    private static function loginCookieName(): string
    {
        $options = Helper::options();
        $rootUrl = rtrim((string) ($options->rootUrl ?? ''), '/');
        if ($rootUrl === '') {
            $rootUrl = rtrim((string) $options->siteUrl, '/');
        }
        return md5($rootUrl) . '__typecho_uid';
    }

    /**
     * 计算 Nginx 规则要用的路径：站点子目录、Nginx 站点根目录、静态目录对应的 URL 路径
     *
     * @return array{location:string,urlBase:string,docRoot:string,staticUrl:string,staticInDocRoot:bool,notes:array<int,string>}
     */
    private static function staticUrlInfo(): array
    {
        $siteUrl = (string) Helper::options()->siteUrl;
        $prefix = trim((string) parse_url($siteUrl, PHP_URL_PATH), '/');
        $urlBase = $prefix === '' ? '' : '/' . $prefix;
        $location = $urlBase === '' ? '/' : $urlBase . '/';

        $root = rtrim(str_replace('\\', '/', (string) __TYPECHO_ROOT_DIR__), '/');
        $docRoot = $root;
        if ($prefix !== '') {
            $suffix = '/' . $prefix;
            if (strlen($root) > strlen($suffix) && substr($root, -strlen($suffix)) === $suffix) {
                $docRoot = substr($root, 0, -strlen($suffix));
            }
        }
        $docRoot = rtrim($docRoot, '/');

        $notes = [];
        $staticRoot = self::staticRoot();
        if ($staticRoot === $docRoot . '/' . self::STATIC_DIR) {
            $staticUrl = '/' . self::STATIC_DIR;
        } elseif ($docRoot !== '' && strpos($staticRoot, $docRoot . '/') === 0) {
            $staticUrl = '/' . ltrim(substr($staticRoot, strlen($docRoot)), '/');
        } else {
            $staticUrl = '/' . self::STATIC_DIR;
            $notes[] = _t(
                '当前“静态文件根目录”（%s）不在 Nginx 站点根目录（%s）下，下面规则里的 /_static 路径不能直接使用：'
                . '请把静态文件根目录改回站点根目录下的 _static，或按实际目录手动修改规则中的 /_static。',
                $staticRoot,
                $docRoot
            );
        }

        $inDoc = $docRoot !== '' && strpos($staticRoot . '/', $docRoot . '/') === 0;

        return [
            'location' => $location,
            'urlBase' => $urlBase,
            'docRoot' => $docRoot,
            'staticUrl' => $staticUrl,
            'staticInDocRoot' => $inDoc,
            'notes' => $notes,
        ];
    }

    // ---------------------------------------------------------------- 环境检测

    /**
     * 当前 Typecho 版本号
     *
     * @return string
     */
    private static function typechoVersion(): string
    {
        if (defined('\Typecho\Common::VERSION')) {
            return (string) constant('\Typecho\Common::VERSION');
        }
        return '0';
    }

    /**
     * Web 服务器类型：nginx | apache | litespeed | other
     *
     * @return array{0:string,1:string} [类型, 原始 SERVER_SOFTWARE]
     */
    private static function serverSoftware(): array
    {
        $raw = isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : '';
        $lower = strtolower($raw);
        if (strpos($lower, 'nginx') !== false || strpos($lower, 'tengine') !== false || strpos($lower, 'openresty') !== false) {
            return ['nginx', $raw];
        }
        if (strpos($lower, 'apache') !== false) {
            return ['apache', $raw];
        }
        if (strpos($lower, 'litespeed') !== false) {
            return ['litespeed', $raw];
        }
        return ['other', $raw];
    }

    /**
     * 目录可写检测：目录存在则看是否可写；不存在则看最近一级已存在的上级目录是否可写
     *
     * @param string $dir
     * @return array{0:bool,1:string} [是否可写, 实际检测的目录]
     */
    private static function dirWritable(string $dir): array
    {
        $probe = $dir;
        for ($i = 0; $i < 20 && $probe !== '' && !is_dir($probe); $i++) {
            $parent = str_replace('\\', '/', dirname($probe));
            if ($parent === $probe) {
                break;
            }
            $probe = $parent;
        }
        if (!is_dir($probe)) {
            return [false, $probe];
        }
        return [is_writable($probe), $probe];
    }

    /**
     * open_basedir 是否允许访问某个路径（未设置 open_basedir 时恒为 true）
     *
     * @param string $path
     * @return bool
     */
    private static function openBasedirAllows(string $path): bool
    {
        $ob = (string) ini_get('open_basedir');
        if ($ob === '') {
            return true;
        }
        $path = rtrim(str_replace('\\', '/', $path), '/') . '/';
        foreach (explode(PATH_SEPARATOR, $ob) as $allowed) {
            $allowed = str_replace('\\', '/', trim($allowed));
            if ($allowed === '') {
                continue;
            }
            if (strpos($path, rtrim($allowed, '/') . '/') === 0 || strpos($path, $allowed) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * 基础环境检测（每次打开设置页都会执行，只读、不发网络请求）
     *
     * @return array<int, array{0:string,1:string,2:string}> [状态 ok|warn|fail|info, 项目, 说明]
     */
    private static function envChecks(): array
    {
        $rows = [];
        $options = Helper::options();

        // PHP 版本
        $rows[] = version_compare(PHP_VERSION, self::MIN_PHP, '>=')
            ? ['ok', _t('PHP 版本'), PHP_VERSION]
            : ['fail', _t('PHP 版本'), _t('当前 %s，需要 %s 或更高。建议升级到 PHP 8.x。宝塔：软件商店安装新版 PHP，再到 网站 → 设置 → PHP版本 切换。', PHP_VERSION, self::MIN_PHP)];

        // Typecho 版本
        $tv = self::typechoVersion();
        $rows[] = version_compare($tv, self::MIN_TYPECHO, '>=')
            ? ['ok', _t('Typecho 版本'), $tv]
            : ['fail', _t('Typecho 版本'), _t('当前 %s，需要 %s 或更高。', $tv, self::MIN_TYPECHO)];

        // Web 服务器
        [$server, $serverRaw] = self::serverSoftware();
        $serverLabel = $serverRaw !== '' ? $serverRaw : _t('未知');
        if ($server === 'nginx') {
            $rows[] = ['ok', _t('Web 服务器'), $serverLabel];
        } elseif ($server === 'apache' || $server === 'litespeed') {
            $rows[] = ['warn', _t('Web 服务器'), _t('%s：插件只提供 Nginx 规则。静态页仍会通过 PHP 兜底输出（比 Nginx 直接输出慢）。宝塔用户可在软件商店改装 Nginx。', $serverLabel)];
        } else {
            $rows[] = ['info', _t('Web 服务器'), _t('%s：无法确认是否为 Nginx，请以下方“连通性检测”的结果为准。', $serverLabel)];
        }

        // 宝塔面板
        if (@is_dir('/www/server/panel')) {
            $rows[] = ['info', _t('宝塔面板'), _t('已检测到宝塔。伪静态规则请粘贴到 网站 → 设置 → 伪静态，并先清空原有内容（包括选过的 typecho 预设），否则 Nginx 会报 duplicate location。')];
        }

        // 永久链接重写
        $rows[] = !empty($options->rewrite)
            ? ['ok', _t('永久链接重写'), _t('已启用')]
            : ['fail', _t('永久链接重写'), _t('未启用，网址里带 index.php 时无法生成静态页。请到 设置 → 永久链接 启用“地址重写”。')];

        // PHP 扩展
        $curl = function_exists('curl_init');
        $fopen = (bool) ini_get('allow_url_fopen');
        if ($curl) {
            $rows[] = ['ok', _t('HTTP 请求（curl）'), _t('可用')];
        } elseif ($fopen) {
            $rows[] = ['warn', _t('HTTP 请求（curl）'), _t('curl 扩展未安装，改用 allow_url_fopen，可以工作但超时控制较差。建议安装 curl 扩展。')];
        } else {
            $rows[] = ['fail', _t('HTTP 请求（curl）'), _t('curl 扩展未安装且 allow_url_fopen 已关闭，插件无法抓取页面生成静态文件。')];
        }
        $missing = [];
        foreach (['json', 'mbstring', 'openssl', 'dom'] as $ext) {
            if (!extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }
        $rows[] = empty($missing)
            ? ['ok', _t('PHP 扩展'), 'json / mbstring / openssl / dom']
            : ['warn', _t('PHP 扩展'), _t('缺少：%s。缺 mbstring 会影响摘要截取，缺 openssl 时无法抓取 https 地址，缺 dom 时 FAQ 识别改用简易方式。', implode(', ', $missing))];

        // 后台队列
        $rows[] = function_exists('fastcgi_finish_request')
            ? ['ok', _t('后台生成'), _t('PHP-FPM，发布文章后先返回页面再在后台生成静态页')]
            : ['info', _t('后台生成'), _t('非 PHP-FPM 环境，发布文章时会等静态页生成完再返回（多 1～2 秒），不影响使用。')];

        // 静态目录
        $staticRoot = self::staticRoot();
        [$writable, $checked] = self::dirWritable($staticRoot);
        if (!self::openBasedirAllows($staticRoot)) {
            $rows[] = ['fail', _t('静态文件目录'), _t('%s 不在 open_basedir 允许范围内（%s）。宝塔：网站 → 设置 → 网站目录，关闭“防跨站攻击”，或把静态目录改到允许范围内。', $staticRoot, (string) ini_get('open_basedir'))];
        } elseif (!$writable) {
            $rows[] = ['fail', _t('静态文件目录'), _t('%s 不可写（检测目录：%s）。请把该目录的所有者改为运行 PHP 的用户（宝塔一般是 www），权限 755。', $staticRoot, $checked)];
        } else {
            $rows[] = ['ok', _t('静态文件目录'), $staticRoot . (is_dir($staticRoot) ? '' : _t('（尚未创建，首次生成时自动创建）'))];
        }

        $paths = self::staticUrlInfo();
        if (!$paths['staticInDocRoot']) {
            $rows[] = ['fail', _t('静态目录位置'), _t('静态目录不在 Nginx 站点根目录（%s）下，Nginx 无法直接输出。请改回默认值：%s', $paths['docRoot'], self::defaultStaticRoot())];
        }

        // 站点根目录是否与 Web 服务器一致
        $docRootServer = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim(str_replace('\\', '/', (string) $_SERVER['DOCUMENT_ROOT']), '/') : '';
        if ($docRootServer !== '' && $paths['docRoot'] !== '') {
            $a = realpath($docRootServer);
            $b = realpath($paths['docRoot']);
            if ($a !== false && $b !== false && rtrim(str_replace('\\', '/', $a), '/') !== rtrim(str_replace('\\', '/', $b), '/')) {
                $rows[] = ['warn', _t('站点根目录'), _t('Web 服务器的站点根目录是 %s，插件推算的是 %s。两者不一致时规则里的静态路径可能对不上，请以下方“连通性检测”为准。', $docRootServer, $paths['docRoot'])];
            }
        }

        return $rows;
    }

    /**
     * 连通性检测：回环访问、Nginx 静态规则、/_static 直接访问拦截、登录绕过、Waline 服务器
     * 会在静态目录里临时写入一个探针文件，检测结束后立即删除。
     *
     * @return array<int, array{0:string,1:string,2:string}>
     */
    private static function envLiveTests(): array
    {
        $rows = [];
        $options = Helper::options();
        $cfg = self::settings();
        $base = trim((string) $cfg->fetch_base);
        if ($base === '') {
            $base = (string) $options->siteUrl;
        }
        $base = rtrim($base, '/');

        // 1) 回环访问首页
        $home = $base . '/';
        [$code, $body, $headers, $err, $ms] = self::probeGet($home, $cfg);
        $loopOk = $code === 200;
        if ($loopOk) {
            $rows[] = ['ok', _t('回环访问'), _t('%s → HTTP 200，%d 毫秒', $home, $ms)];
        } else {
            $rows[] = ['fail', _t('回环访问'), _t('%s → HTTP %d %s。服务器访问不到自己，静态页无法生成。可在“抓取基础地址”改填 http://127.0.0.1（并在 Nginx 里让该地址指向本站），或检查防火墙 / DNS。', $home, $code, $err)];
        }
        if (isset($headers['cf-ray'])) {
            $rows[] = ['info', _t('Cloudflare'), (self::cfEnabled() ? _t('回环请求经过了 Cloudflare。已开启“自动清除 Cloudflare 缓存”（其它设置）。') : _t('回环请求经过了 Cloudflare。若 Cloudflare 缓存了 HTML 页面，建议在“其它设置”里开启“自动清除 Cloudflare 缓存”。'))];
        }

        // 2) 静态规则：写入探针文件，再匿名访问对应网址
        $paths = self::staticUrlInfo();
        $token = bin2hex(random_bytes(8));
        $probeSeg = '__typechohub-probe-' . substr($token, 0, 6);
        $probePath = $paths['urlBase'] . '/' . $probeSeg . '/';
        $rel = self::staticRel($probePath);
        $root = self::staticRoot();
        $written = false;
        if ($rel !== null && self::ensureDir(dirname($root . '/' . $rel))) {
            $written = self::atomicWrite($root . '/' . $rel, '<!doctype html><title>TypechoHub probe</title>' . $token);
        }
        if (!$loopOk) {
            $rows[] = ['info', _t('静态规则'), _t('回环访问失败，跳过静态规则检测。')];
            if ($written) {
                self::deleteRel($rel);
            }
        } elseif (!$written) {
            $rows[] = ['fail', _t('静态规则'), _t('无法在静态目录写入探针文件（%s），请先解决上面“静态文件目录”的问题。', $root)];
        } else {
            $probeUrl = rtrim(self::buildFetchUrl($base, $probePath, ''), '?');
            [$code, $body, $headers] = self::probeGet($probeUrl, $cfg);
            $hit = $body !== null && strpos($body, $token) !== false;
            $viaPhp = isset($headers['x-jtsr-served']);
            if ($hit && !$viaPhp) {
                $rows[] = ['ok', _t('静态规则'), _t('Nginx 已直接输出静态文件，规则生效。')];
            } elseif ($hit) {
                $rows[] = ['warn', _t('静态规则'), _t('静态页由 PHP 兜底输出，说明 Nginx 规则还没生效。请把“基础设置”里的 Nginx 规则粘贴到伪静态配置并保存（宝塔保存后会自动重载）。')];
            } else {
                $rows[] = ['fail', _t('静态规则'), _t('访问 %s 没有拿到探针文件（HTTP %d）。请检查 Nginx 规则是否已保存、静态文件根目录是否在站点根目录下。', $probeUrl, $code)];
            }

            // 3) 登录用户应绕过静态页
            if ($hit && !$viaPhp) {
                [$code, $body, $headers] = self::probeGet($probeUrl, $cfg, ['Cookie: ' . self::loginCookieName() . '=1']);
                if ($body === null || strpos($body, $token) === false) {
                    $rows[] = ['ok', _t('登录绕过'), _t('登录状态下走动态页，规则正常。')];
                } elseif (isset($headers['x-jtsr-served'])) {
                    // Nginx 已放行到 PHP，是 PHP 兜底按回环地址的 Cookie 前缀没认出登录状态（抓取地址与站点地址不同时会这样）
                    $rows[] = ['ok', _t('登录绕过'), _t('Nginx 规则已对登录用户放行。')];
                } else {
                    $rows[] = ['warn', _t('登录绕过'), _t('登录状态下仍然输出静态页，后台编辑后前台不会马上看到变化。请使用插件生成的规则（Cookie 名带站点前缀）。')];
                }
            }

            // 4) 直接访问静态目录应被拦截
            $origin = self::urlOrigin($base);
            if ($origin !== '') {
                $directUrl = $origin . $paths['staticUrl'] . '/' . $rel;
                [$code, $body] = self::probeGet($directUrl, $cfg);
                if ($code === 0) {
                    $rows[] = ['info', _t('静态目录保护'), _t('无法访问 %s，未能检测。', $directUrl)];
                } else {
                    $rows[] = ($body === null || strpos($body, $token) === false)
                        ? ['ok', _t('静态目录保护'), _t('直接访问 %s/ 已被拦截（HTTP %d）。', $paths['staticUrl'], $code)]
                        : ['warn', _t('静态目录保护'), _t('可以直接访问 %s/ 下的文件（会暴露 .manifest.json 等内部文件）。请确认规则里的 location ^~ %s/ { internal; } 已加上。', $paths['staticUrl'], $paths['staticUrl'])];
                }
            }

            self::deleteRel($rel);
        }

        // 5) Waline 服务器
        if (self::commentSystem() === '2') {
            $server = self::validHttpUrl(rtrim(trim((string) $cfg->waline_server), '/'));
            if ($server === '') {
                $rows[] = ['fail', _t('Waline 服务器'), _t('已选择 Waline，但“Waline 服务端地址”为空或格式不对。')];
            } else {
                $url = $server . '/api/comment?path=' . rawurlencode('/') . '&page=1&pageSize=1&lang=zh-CN';
                [$code, $body, , $err, $ms] = self::probeGet($url, $cfg, self::walineHeaders());
                $json = $body !== null ? json_decode($body, true) : null;
                if ($code === 200 && is_array($json)) {
                    $rows[] = ['ok', _t('Waline 服务器'), _t('%s 可以访问，%d 毫秒', $server, $ms)];
                } else {
                    $hint = $code === 403 ? _t('Waline 拒绝了请求：请检查 Cloudflare Worker 里的 SECURE_DOMAINS 是否包含本站域名（%s）。', (string) parse_url((string) Helper::options()->siteUrl, PHP_URL_HOST)) : '';
                    $rows[] = ['warn', _t('Waline 服务器'), _t('%s → HTTP %d %s。服务器端拿不到评论快照（访客浏览器能访问时评论区仍可正常加载）。', $server, $code, $err) . $hint];
                }
            }
        }

        return $rows;
    }

    /**
     * 取 URL 的 scheme://host[:port]
     *
     * @param string $url
     * @return string
     */
    private static function urlOrigin(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '';
        }
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '');
    }

    /**
     * 检测用 GET：返回状态码、正文、响应头（小写键）、错误、耗时（毫秒）。不跟随跳转。
     *
     * @param string $url
     * @param \Typecho\Config $cfg
     * @param array $extraHeaders
     * @return array{0:int,1:?string,2:array<string,string>,3:string,4:int}
     */
    private static function probeGet(string $url, \Typecho\Config $cfg, array $extraHeaders = []): array
    {
        $verify = (string) $cfg->verify_ssl !== '0';
        $headers = [];
        $start = microtime(true);
        $reqHeaders = array_merge(['Accept: text/html,application/json', 'Cache-Control: no-cache'], $extraHeaders);

        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_HTTPHEADER => $reqHeaders,
                CURLOPT_USERAGENT => 'TypechoHub/1.0 (env check)',
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$headers) {
                    $pos = strpos($line, ':');
                    if ($pos !== false) {
                        $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                    }
                    return strlen($line);
                },
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            $ms = (int) round((microtime(true) - $start) * 1000);
            return [$code, $body === false ? null : (string) $body, $headers, $error, $ms];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 8,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => implode("\r\n", $reqHeaders) . "\r\nUser-Agent: TypechoHub/1.0 (env check)\r\n",
            ],
            'ssl' => ['verify_peer' => $verify, 'verify_peer_name' => $verify],
        ]);
        $body = @file_get_contents($url, false, $context);
        $code = 0;
        foreach ((array) ($http_response_header ?? []) as $i => $line) {
            if ($i === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $code = (int) $m[1];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        $ms = (int) round((microtime(true) - $start) * 1000);
        return [$code, $body === false ? null : (string) $body, $headers, $body === false ? 'stream request failed' : '', $ms];
    }

    /**
     * “环境检测”标签内容：基础检测 + 连通性检测按钮与结果
     *
     * @return Layout
     */
    private static function envPanel(): Layout
    {
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $icons = ['ok' => '✔', 'warn' => '!', 'fail' => '✖', 'info' => 'i'];
        $labels = ['ok' => _t('通过'), 'warn' => _t('注意'), 'fail' => _t('未通过'), 'info' => _t('提示')];
        $table = function (array $rows) use ($esc, $icons, $labels): string {
            $h = '<table class="jth-env-table"><tbody>';
            foreach ($rows as $r) {
                [$st, $name, $detail] = $r;
                $h .= '<tr class="is-' . $esc($st) . '"><td class="jth-env-st"><span class="jth-env-ico" aria-hidden="true">' . $icons[$st] . '</span><span class="jth-env-stl">' . $esc($labels[$st]) . '</span></td>'
                    . '<th scope="row">' . $esc($name) . '</th><td>' . $esc($detail) . '</td></tr>';
            }
            return $h . '</tbody></table>';
        };
        $summary = function (array $rows) use ($esc): string {
            $n = ['fail' => 0, 'warn' => 0];
            foreach ($rows as $r) {
                if (isset($n[$r[0]])) {
                    $n[$r[0]]++;
                }
            }
            if ($n['fail'] > 0) {
                return '<div class="jth-env-sum is-fail">' . $esc(_t('有 %d 项未通过，请按说明处理。', $n['fail'])) . '</div>';
            }
            if ($n['warn'] > 0) {
                return '<div class="jth-env-sum is-warn">' . $esc(_t('可以使用，有 %d 项建议处理。', $n['warn'])) . '</div>';
            }
            return '<div class="jth-env-sum is-ok">' . $esc(_t('全部通过。')) . '</div>';
        };

        $base = self::envChecks();

        $live = '';
        $wantLive = isset($_GET['jtsr_action']) && $_GET['jtsr_action'] === 'env_test';
        if ($wantLive) {
            Security::alloc()->protect();
            @set_time_limit(60);
            $liveRows = self::envLiveTests();
            $live = $summary($liveRows) . $table($liveRows);
        }

        $security = Security::alloc();
        $url = Common::url('options-plugin.php?config=' . self::pluginName() . '&jtsr_action=env_test', (string) Helper::options()->adminUrl);
        $testLink = $esc($security->getTokenUrl($url) . '#jth-tab-env');

        $css = '.jth-env{margin:0 0 18px;border:1px solid #e2e9ee;border-radius:8px;background:#fff;overflow:hidden;font-size:13px;color:#3b4a54;}'
            . '.jth-env-head{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;padding:10px 14px;background:#f3f8fb;border-bottom:1px solid #e4edf2;}'
            . '.jth-env-title{font-size:14px;font-weight:700;color:#243746;}'
            . '.jth-env-table{width:100%;border-collapse:collapse;}'
            . '.jth-env-table th,.jth-env-table td{padding:8px 14px;border-top:1px solid #eef3f6;text-align:left;vertical-align:top;line-height:1.6;overflow-wrap:anywhere;}'
            . '.jth-env-table tr:first-child th,.jth-env-table tr:first-child td{border-top:none;}'
            . '.jth-env-table th{width:130px;font-weight:600;color:#3f5866;white-space:nowrap;}'
            . '.jth-env-st{width:74px;white-space:nowrap;}'
            . '.jth-env-ico{display:inline-block;width:18px;height:18px;margin-right:4px;border-radius:50%;color:#fff;font-size:11px;font-weight:700;line-height:18px;text-align:center;vertical-align:-3px;}'
            . '.jth-env-stl{font-size:12px;font-weight:600;}'
            . '.is-ok .jth-env-ico{background:#2e8b57;}.is-ok .jth-env-stl{color:#24704a;}'
            . '.is-warn .jth-env-ico{background:#c77c02;}.is-warn .jth-env-stl{color:#8a5600;}'
            . '.is-fail .jth-env-ico{background:#c0392b;}.is-fail .jth-env-stl{color:#a2281c;}'
            . '.is-info .jth-env-ico{background:#3c7290;}.is-info .jth-env-stl{color:#2d5a73;}'
            . 'tr.is-fail{background:#fdf6f5;}tr.is-warn{background:#fffaf0;}'
            . '.jth-env-sum{padding:8px 14px;font-weight:600;border-bottom:1px solid #eef3f6;}'
            . '.jth-env-sum.is-ok{color:#24704a;background:#f1faf5;}.jth-env-sum.is-warn{color:#8a5600;background:#fffaf0;}.jth-env-sum.is-fail{color:#a2281c;background:#fdf6f5;}'
            . '.jth-env-note{padding:8px 14px;font-size:12px;color:#5b6e7b;line-height:1.7;border-top:1px solid #eef3f6;}'
            . '.jth-env a.jth-env-btn{display:inline-flex;align-items:center;height:30px;padding:0 12px;border-radius:6px;background:linear-gradient(135deg,#4f95b8 0%,#3a7492 100%);color:#fff;font-size:12px;font-weight:600;text-decoration:none;}'
            . '.jth-env a.jth-env-btn:hover{background:linear-gradient(135deg,#4a8cae 0%,#2f6480 100%);color:#fff;}'
            . '@media(max-width:600px){.jth-env-table th{width:auto;white-space:normal;}.jth-env-table tr{display:block;padding:6px 0;}.jth-env-table th,.jth-env-table td{display:block;border:none;padding:2px 14px;}}';

        $html = '<style>' . $css . '</style>'
            . '<div class="jth-env">'
            . '<div class="jth-env-head"><div class="jth-env-title">' . _t('基础环境') . '</div></div>'
            . $summary($base) . $table($base)
            . '</div>'
            . '<div class="jth-env" id="jth-env-live">'
            . '<div class="jth-env-head"><div class="jth-env-title">' . _t('连通性检测') . '</div>'
            . '<a class="jth-env-btn" href="' . $testLink . '">' . ($wantLive ? _t('重新检测') : _t('开始检测')) . '</a></div>'
            . ($live !== '' ? $live : '<div class="jth-env-note">' . _t('点击“开始检测”：插件会访问一次本站首页，并在静态目录里临时放一个探针文件，检查 Nginx 规则是否生效、登录绕过是否正常、静态目录是否禁止直接访问；选了 Waline 时还会检查 Waline 服务器。探针文件检测完立即删除，不影响线上页面。') . '</div>')
            . '<div class="jth-env-note">' . _t('修改 Nginx 规则或插件设置后，可以再点一次检测确认。') . '</div>'
            . '</div>';

        $box = new Layout('div', ['class' => 'jth-env-wrap', 'data-jth-pane-target' => 'env']);
        $box->html($html);
        return $box;
    }

    /**
     * “其它设置”标签的占位说明
     *
     * @return Layout
     */
    private static function otherSettingsNote(): Layout
    {
        $css = '<style>.jth-cf-box{padding:12px 14px;margin:0 0 12px;background:#f8fafb;border:1px solid #dbe8f0;border-radius:8px;font-size:13px;line-height:1.8;color:#3d4f5c;overflow-wrap:anywhere;}'
            . '.jth-cf-box h4{margin:0 0 6px;font-size:14px;}.jth-cf-box p{margin:6px 0;}'
            . '.jth-cf-last{padding:6px 10px;border-radius:6px;background:#eef3f6;margin:8px 0;}.jth-cf-last.is-ok{background:#e9f6ec;color:#22633a;}.jth-cf-last.is-bad{background:#fbecec;color:#9b2c2c;}'
            . '.jth-cf-hint{color:#6b7c88;font-size:12px;}</style>';
        $css .= '<style>.jth-io-row{display:flex;flex-wrap:wrap;gap:8px 14px;align-items:center;}.jth-io-msg{font-size:12px;}.jth-io-msg.is-ok{color:#22633a;}.jth-io-msg.is-bad{color:#9b2c2c;}</style>';
        $html = $css . self::settingsIoHtml() . self::cfPanelHtml();
        $box = new Layout('div', ['class' => 'jth-other-wrap', 'data-jth-pane-target' => 'other', 'data-jth-pane-first' => '1']);
        $box->html($html);
        return $box;
    }

    /**
     * 设置页标签切换脚本：把设置项按名称分到“基础设置 / SEO / 评论区管理 / 其它设置”四个标签，
     * 并按所选评论系统显示对应设置。脚本未执行时所有设置项照常全部显示，不影响保存。
     *
     * @return Layout
     */
    private static function tabsScript(): Layout
    {
        $map = [
            'static_root' => 'basic',
            'fetch_base' => 'basic',
            'verify_ssl' => 'basic',
            'static_lists' => 'basic',
            'static_list_pages' => 'basic',
            'static_pages' => 'basic',
            'rebuild_neighbors' => 'basic',
            'daily_rebuild' => 'basic',
            'jth_nostatic_note' => 'basic',
            'structured_data' => 'seo',
            'schema_home_name' => 'seo',
            'schema_home_url' => 'seo',
            'schema_blog_name' => 'seo',
            'schema_blog_url' => 'seo',
            'schema_org_name' => 'seo',
            'schema_org_url' => 'seo',
            'schema_org_logo' => 'seo',
            'schema_identity' => 'seo',
            'schema_org_type' => 'seo',
            'schema_site_name' => 'seo',
            'schema_site_alt' => 'seo',
            'schema_site_desc' => 'seo',
            'schema_same_as' => 'seo',
            'schema_custom_jsonld' => 'seo',
            'faq_schema' => 'seo',
            'cf_purge' => 'other',
            'cf_zone_id' => 'other',
            'cf_api_token' => 'other',
            'update_check' => 'other',
            'notice_enable' => 'other',
            'uninstall_purge' => 'other',
            'comment_system' => 'comments',
            'rebuild_on_comment' => 'comments',
            'garrul_api' => 'comments',
            'garrul_lazy' => 'comments',
            'garrul_ssr' => 'comments',
            'waline_server' => 'comments',
            'waline_ssr' => 'comments',
            'waline_cdn' => 'comments',
            'twikoo_env' => 'comments',
            'artalk_server' => 'comments',
            'artalk_site' => 'comments',
            'giscus_repo' => 'comments',
            'giscus_repo_id' => 'comments',
            'giscus_category' => 'comments',
            'giscus_category_id' => 'comments',
            'giscus_mapping' => 'comments',
            'comment_lazy' => 'comments',
            'comment_custom_code' => 'comments',
            'comment_container' => 'comments',
        ];
        $deps = [
            '0' => ['rebuild_on_comment'],
            '1' => ['garrul_api', 'garrul_lazy', 'garrul_ssr', 'comment_container'],
            '2' => ['waline_server', 'waline_ssr', 'waline_cdn', 'comment_lazy', 'comment_container'],
            '3' => ['twikoo_env', 'comment_lazy', 'comment_container'],
            '4' => ['artalk_server', 'artalk_site', 'comment_lazy', 'comment_container'],
            '5' => ['giscus_repo', 'giscus_repo_id', 'giscus_category', 'giscus_category_id', 'giscus_mapping', 'comment_container'],
            '6' => ['comment_custom_code', 'comment_lazy', 'comment_container'],
        ];
        $mapJson = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $folds = [
            ['key' => 'breadcrumb', 'title' => _t('面包屑设置'), 'items' => ['schema_home_name', 'schema_home_url', 'schema_blog_name', 'schema_blog_url'], 'summary' => ['schema_home_name', 'schema_blog_name'], 'sep' => ' → '],
            ['key' => 'identity', 'title' => _t('网站身份设置'), 'hint' => self::identityHintHtml(), 'items' => ['schema_identity', 'schema_org_type', 'schema_site_name', 'schema_site_alt', 'schema_site_desc', 'schema_org_name', 'schema_org_url', 'schema_org_logo', 'schema_same_as', 'schema_custom_jsonld'], 'summary' => ['schema_identity', 'schema_org_type', 'schema_org_name']],
        ];
        $foldsJson = json_encode($folds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $depsJson = json_encode($deps, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $js = '(function(){function init(){'
            . 'var form=document.querySelector(\'form[action*="plugins-edit"]\')||document.querySelector(".typecho-page-main form");'
            . 'if(!form){return;}'
            . 'var tabsBar=form.querySelector(".jth-tabs");if(!tabsBar){return;}'
            . 'var map=' . $mapJson . ';'
            . 'var deps=' . $depsJson . ';'
            . 'var keys=["basic","seo","comments","env","other","license"];'
            . 'var panes={};var wrap=document.createElement("div");wrap.className="jth-panes";'
            . 'for(var i=0;i<keys.length;i++){var p=document.createElement("div");p.className="jth-pane";p.setAttribute("data-jth-pane",keys[i]);panes[keys[i]]=p;wrap.appendChild(p);}'
            . 'tabsBar.parentNode.insertBefore(wrap,tabsBar.nextSibling);'
            . 'var opts=form.querySelectorAll(".typecho-option");'
            . 'for(var j=0;j<opts.length;j++){var el=opts[j];'
            . 'if(el.className&&el.className.indexOf("typecho-option-submit")!==-1){continue;}'
            . 'var id=el.id||"";var m=/^typecho-option-item-(.+?)-\\d+$/.exec(id);var name=m?m[1]:"";'
            . 'if(!name){var inp=el.querySelector("[name]");name=inp?inp.getAttribute("name"):"";}'
            . 'if(!name){continue;}'
            . 'var tab=map[name]||"other";panes[tab].appendChild(el);}'
            . 'var extras=form.querySelectorAll("[data-jth-pane-target]");'
            . 'for(var k=0;k<extras.length;k++){var ex=extras[k];var tgt=ex.getAttribute("data-jth-pane-target")||"other";if(!panes[tgt]){continue;}'
            . 'if(ex.getAttribute("data-jth-pane-first")){panes[tgt].insertBefore(ex,panes[tgt].firstChild);}else{panes[tgt].appendChild(ex);}}'
            // SEO 标签里的折叠面板（<details>）：面包屑设置、网站身份设置
            . 'var folds=' . $foldsJson . ';'
            . 'function fOpt(n){return form.querySelector(\'.typecho-option[id^="typecho-option-item-\'+n+\'-"]\');}'
            . 'function fVal(n){var c=form.querySelector(\'[name="\'+n+\'"]:checked\');if(c){var l=c.parentNode&&c.parentNode.querySelector("label[for=\'"+c.id+"\']");return l?l.textContent:c.value;}var e=form.querySelector(\'[name="\'+n+\'"]\');return e?(e.value||e.getAttribute("placeholder")||""):"";}'
            . 'var foldEls=[];'
            . 'for(var fi=0;fi<folds.length;fi++){var fd=folds[fi];var first=fOpt(fd.items[0]);if(!first){continue;}'
            . 'var det=document.createElement("details");det.className="jth-fold";det.setAttribute("data-jth-fold",fd.key);'
            . 'var sm=document.createElement("summary");sm.innerHTML=\'<span class="jth-fold-title"></span><span class="jth-fold-sum"></span>\';sm.firstChild.textContent=fd.title;det.appendChild(sm);'
            . 'var body=document.createElement("div");body.className="jth-fold-body";det.appendChild(body);'
            . 'if(fd.hint){var hn=document.createElement("div");hn.className="jth-fold-hint";hn.innerHTML=fd.hint;body.appendChild(hn);}'
            . 'first.parentNode.insertBefore(det,first);'
            . 'for(var fj=0;fj<fd.items.length;fj++){var o=fOpt(fd.items[fj]);if(o){body.appendChild(o);}}'
            . 'try{if(localStorage.getItem("jth_fold_"+fd.key)==="1"){det.open=true;}}catch(e){}'
            . 'if(body.querySelector(".error,.message.error")){det.open=true;}'
            . '(function(d,k){d.addEventListener("toggle",function(){try{localStorage.setItem("jth_fold_"+k,d.open?"1":"0");}catch(e){}});})(det,fd.key);'
            . 'foldEls.push([det,fd]);}'
            . 'function fSum(){for(var i=0;i<foldEls.length;i++){var d=foldEls[i][0],fd=foldEls[i][1],parts=[];'
            . 'for(var j=0;j<fd.summary.length;j++){var v=String(fVal(fd.summary[j])||"").replace(/（[^）]*）/g,"").trim();if(v){parts.push(v.length>24?v.slice(0,24)+"…":v);}}'
            . 'd.querySelector(".jth-fold-sum").textContent=parts.length?" · "+parts.join(fd.sep||" · "):"";}}'
            . 'fSum();form.addEventListener("input",fSum);form.addEventListener("change",fSum);'
            . 'var commentRadios=form.querySelectorAll(\'input[name="comment_system"]\');'
            . 'var allDep=[];for(var dk in deps){if(Object.prototype.hasOwnProperty.call(deps,dk)){allDep=allDep.concat(deps[dk]);}}'
            . 'function optByName(n){return form.querySelector(\'.typecho-option[id^="typecho-option-item-\'+n+\'-"]\');}'
            . 'function updateDeps(){var val="0";for(var i=0;i<commentRadios.length;i++){if(commentRadios[i].checked){val=commentRadios[i].value;break;}}'
            . 'var show=deps[val]||[];for(var i=0;i<allDep.length;i++){var e=optByName(allDep[i]);if(e){e.style.display=show.indexOf(allDep[i])!==-1?"":"none";}}}'
            . 'for(var i=0;i<commentRadios.length;i++){commentRadios[i].addEventListener("change",updateDeps);}'
            . 'updateDeps();'
            . 'var tabBtns=tabsBar.querySelectorAll(".jth-tab");'
            . 'function activate(key,remember){if(!panes[key]){key="basic";}'
            . 'for(var i=0;i<keys.length;i++){panes[keys[i]].className="jth-pane"+(keys[i]===key?" is-active":"");}'
            . 'for(var i=0;i<tabBtns.length;i++){tabBtns[i].className="jth-tab"+(tabBtns[i].getAttribute("data-jth-tab")===key?" is-active":"");}'
            . 'if(remember){try{localStorage.setItem("jth_tab",key);}catch(e){}}}'
            . 'for(var i=0;i<tabBtns.length;i++){(function(btn){btn.addEventListener("click",function(){activate(btn.getAttribute("data-jth-tab"),true);});})(tabBtns[i]);}'
            . 'document.addEventListener("click",function(e){var t=e.target&&e.target.closest?e.target.closest("[data-jth-goto]"):null;if(t){e.preventDefault();activate(t.getAttribute("data-jth-goto"),true);if(tabsBar.scrollIntoView){tabsBar.scrollIntoView();}}});'
            . 'var active="basic";'
            . 'var errEl=wrap.querySelector(".message.error,.error");'
            . 'if(errEl){var pe=errEl.closest?errEl.closest(".jth-pane"):null;if(pe){active=pe.getAttribute("data-jth-pane")||"basic";}}'
            . 'else{try{var saved=localStorage.getItem("jth_tab");if(saved&&panes[saved]){active=saved;}}catch(e){}'
            . 'var hm=/^#jth-tab-(\\w+)$/.exec(location.hash||"");if(hm&&panes[hm[1]]){active=hm[1];}}'
            . 'activate(active,false);'
            . '}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",init);}else{init();}'
            . '})();';

        $css = '.jth-fold{margin:0 0 14px;border:1px solid #d7e3ea;border-radius:8px;background:#fff;}'
            . '.jth-fold>summary{cursor:pointer;padding:11px 14px;font-weight:600;color:#2d4a5c;list-style:none;user-select:none;overflow-wrap:anywhere;}'
            . '.jth-fold>summary::-webkit-details-marker{display:none;}'
            . '.jth-fold>summary:before{content:"\\25B8";display:inline-block;width:1.1em;color:#7a8a96;transition:transform .15s;}'
            . '.jth-fold[open]>summary:before{transform:rotate(90deg);}'
            . '.jth-fold>summary:focus-visible{outline:2px solid #467b96;outline-offset:2px;border-radius:8px;}'
            . '.jth-fold-sum{font-weight:400;color:#7a8a96;font-size:13px;}'
            . '.jth-fold-body{padding:2px 14px 4px;border-top:1px solid #eef3f6;}'
            . '.jth-fold-hint{margin:12px 0 4px;padding:10px 12px;background:#f3f8fb;border:1px solid #dbe8f0;border-radius:6px;font-size:13px;line-height:1.8;color:#3d4f5c;overflow-wrap:anywhere;}'
            . '.jth-fold-hint code{background:#fff;border:1px solid #dbe8f0;border-radius:4px;padding:0 4px;font-size:12px;}'
            . '.jth-other-note{padding:14px 16px;margin:0 0 18px;border:1px dashed #d7e3ea;border-radius:8px;background:#fafcfd;font-size:13px;color:#7a8a96;line-height:1.7;}';

        $script = new Layout('div', ['class' => 'jth-tabs-script']);
        $script->html('<style>' . $css . '</style><script>' . $js . '</script>');
        return $script;
    }

    /**
     * 统计：文章总数、可静态化文章数、已生成静态文章数、失败文章数与最近一次重建结果
     *
     * @return array{total:int,eligible:int,generated:int,failed:int,failedList:array,last_run:?array}
     */
    private static function buildStats(): array
    {
        $db = Db::get();
        $rows = $db->fetchAll(
            $db->select('cid', 'password')->from('table.contents')
                ->where('type = ?', 'post')
                ->where('status = ?', 'publish')
        );

        $total = is_array($rows) ? count($rows) : 0;
        $eligible = [];
        foreach ((array) $rows as $r) {
            if (trim((string) ($r['password'] ?? '')) === '') {
                $eligible[(int) $r['cid']] = true;
            }
        }

        $generated = 0;
        $manifest = self::readManifest();
        $root = self::staticRoot();
        foreach (array_keys($eligible) as $cid) {
            $key = (string) $cid;
            if (!isset($manifest['posts'][$key])) {
                continue;
            }
            $rel = isset($manifest['posts'][$key]['rel']) ? (string) $manifest['posts'][$key]['rel'] : '';
            if ($rel !== '' && is_file($root . '/' . $rel)) {
                $generated++;
            }
        }

        $status = self::readStatus();
        $failedList = [];
        foreach ($status['failures'] as $key => $info) {
            if (isset($eligible[(int) $key])) {
                $failedList[(int) $key] = is_array($info) ? $info : [];
            }
        }

        return [
            'total' => $total,
            'eligible' => count($eligible),
            'generated' => $generated,
            'failed' => count($failedList),
            'failedList' => $failedList,
            'last_run' => is_array($status['last_run']) ? $status['last_run'] : null,
        ];
    }

    /**
     * 读取运行状态（最近一次维护操作结果 + 重建失败记录）
     *
     * @return array{version:int,last_run:?array,failures:array}
     */
    private static function readStatus(): array
    {
        $empty = ['version' => 1, 'last_run' => null, 'failures' => []];
        $file = self::staticRoot() . '/' . self::STATUS_FILE;
        if (!is_file($file)) {
            return $empty;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) {
            return $empty;
        }
        if (!isset($data['failures']) || !is_array($data['failures'])) {
            $data['failures'] = [];
        }
        if (!array_key_exists('last_run', $data)) {
            $data['last_run'] = null;
        }
        $data['version'] = 1;
        return $data;
    }

    /**
     * 写入运行状态
     *
     * @param array $status
     * @return void
     */
    private static function writeStatus(array $status): void
    {
        $root = self::staticRoot();
        if (!self::ensureDir($root)) {
            return;
        }
        $status['version'] = 1;
        if (!isset($status['failures']) || !is_array($status['failures'])) {
            $status['failures'] = [];
        }
        if (!array_key_exists('last_run', $status)) {
            $status['last_run'] = null;
        }
        $status['updated_at'] = time();
        $json = json_encode($status, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            self::atomicWrite($root . '/' . self::STATUS_FILE, $json);
        }
    }

    /**
     * 记录某篇文章重建失败（写入 .status.json）
     *
     * @param int $cid
     * @param string $reason
     * @param array|null $row 文章行（用于取标题；为空时按 cid 查询）
     * @return bool 恒为 false，便于 return self::recordFailure(...)
     */
    private static function recordFailure(int $cid, string $reason, ?array $row = null): bool
    {
        if ($row === null) {
            $row = self::getPostRow($cid);
        }
        $title = $row !== null ? self::plainText((string) ($row['title'] ?? '')) : '';
        $status = self::readStatus();
        $status['failures'][(string) $cid] = [
            'time' => time(),
            'title' => $title,
            'reason' => $reason,
        ];
        self::writeStatus($status);
        return false;
    }

    /**
     * 清除某篇文章的失败记录（重建成功或文章被删除时）
     *
     * @param int $cid
     * @return void
     */
    private static function clearFailure(int $cid): void
    {
        if (!is_file(self::staticRoot() . '/' . self::STATUS_FILE)) {
            return;
        }
        $status = self::readStatus();
        $key = (string) $cid;
        if (isset($status['failures'][$key])) {
            unset($status['failures'][$key]);
            self::writeStatus($status);
        }
    }

    /**
     * 记录失败并写日志
     *
     * @param int $cid
     * @param string $reason
     * @param array|null $row
     * @return bool 恒为 false
     */
    private static function fail(int $cid, string $reason, ?array $row = null): bool
    {
        self::log('cid=' . $cid . ' ' . $reason);
        return self::recordFailure($cid, $reason, $row);
    }

    /**
     * 记录最近一次维护操作的结果
     *
     * @param string $action rebuild_all|rebuild_stale|clear_all
     * @param int $ok
     * @param int $fail
     * @param int $skipped
     * @param int $total
     * @param int $deleted
     * @return void
     */
    private static function saveLastRun(
        string $action,
        int $ok,
        int $fail,
        int $skipped = 0,
        int $total = 0,
        int $deleted = 0,
        int $listOk = 0,
        int $listFail = 0
    ): void {
        $status = self::readStatus();
        $status['last_run'] = [
            'time' => time(),
            'action' => $action,
            'ok' => $ok,
            'fail' => $fail,
            'skipped' => $skipped,
            'total' => $total,
            'deleted' => $deleted,
            'list_ok' => $listOk,
            'list_fail' => $listFail,
        ];
        self::writeStatus($status);
    }

    /**
     * 处理维护操作（仅管理员，带安全 token 校验）
     *
     * @return void
     */
    private static function handleAdminAction(): void
    {
        $action = isset($_GET['jtsr_action']) ? (string) $_GET['jtsr_action'] : '';
        if (!in_array($action, ['rebuild_all', 'rebuild_stale', 'clear_all', 'cf_test', 'export_settings'], true)) {
            return;
        }

        Security::alloc()->protect();

        if ($action === 'export_settings') {
            self::exportSettings(isset($_GET['secrets']) && (string) $_GET['secrets'] === '1');
            return;
        }

        if ($action === 'cf_test') {
            [$ok, $msg] = self::cfTest();
            Notice::alloc()->set($msg, $ok ? 'success' : 'error');
            $back = Common::url('options-plugin.php?config=' . self::pluginName(), Helper::options()->adminUrl);
            Response::getInstance()->setStatus(302)->setHeader('Location', $back)->respond();
            return;
        }

        @ignore_user_abort(true);
        @set_time_limit(0);

        $ok = 0;
        $fail = 0;

        if ($action === 'clear_all') {
            $count = self::clearAll();
            self::cfPurgeSite();
            self::saveLastRun('clear_all', 0, 0, 0, 0, $count);
            Notice::alloc()->set(_t('已清空 %d 个静态文件', $count), 'success');
        } else {
            [$licOk, $licMsg] = self::licenseCheckForRebuild();
            if (!$licOk) {
                Notice::alloc()->set($licMsg, 'error');
                $back = Common::url('options-plugin.php?config=' . self::pluginName(), Helper::options()->adminUrl);
                Response::getInstance()->setStatus(302)->setHeader('Location', $back)->respond();
                return;
            }
            $res = self::rebuildEverything($action);
            $ok = $res['ok'];
            $fail = $res['fail'];
            $listOk = $res['list_ok'];
            $listFail = $res['list_fail'];

            $listMsg = self::listsEnabled() ? _t('；列表页成功 %d 个，失败 %d 个', $listOk, $listFail) : '';
            if ($fail > 0 || $listFail > 0) {
                Notice::alloc()->set(_t('静态页重建完成：文章 / 页面成功 %d 篇，失败 %d 篇', $ok, $fail) . $listMsg . _t('。失败原因请查看 PHP 错误日志（关键字 TypechoHub）。'), 'notice');
            } else {
                Notice::alloc()->set(_t('静态页重建完成：文章 / 页面成功 %d 篇，失败 %d 篇', $ok, $fail) . $listMsg . '。', 'success');
            }
        }

        $back = Common::url('options-plugin.php?config=' . self::pluginName(), Helper::options()->adminUrl);
        Response::getInstance()->setStatus(302)->setHeader('Location', $back)->respond();
    }

    // ---------------------------------------------------------------- 后台钩子

    /**
     * 发布 / 更新文章后
     *
     * @param mixed $contents
     * @param mixed $edit
     * @return void
     */
    public static function onFinishPublish($contents = null, $edit = null)
    {
        $cid = (int) ($edit->cid ?? 0);
        if ($cid > 0) {
            self::enqueue($cid, 'build');
        }
    }

    /**
     * 批量修改文章状态后
     *
     * @param mixed $status
     * @param mixed $cid
     * @param mixed $edit
     * @return void
     */
    public static function onFinishMark($status = null, $cid = null, $edit = null)
    {
        $cid = (int) $cid;
        if ($cid > 0) {
            self::enqueue($cid, $status === 'publish' ? 'build' : 'delete');
        }
    }

    /**
     * 删除文章后
     *
     * @param mixed $cid
     * @param mixed $edit
     * @return void
     */
    public static function onFinishDelete($cid = null, $edit = null)
    {
        $cid = (int) $cid;
        if ($cid > 0) {
            self::enqueue($cid, 'delete');
        }
    }

    // ---------------------------------------------------------------- 评论钩子（受开关控制）

    /**
     * 前台访客提交评论后：仅当评论“无需审核直接通过”时才重建
     *
     * @param mixed $feedback
     * @return void
     */
    public static function onFeedbackFinishComment($feedback = null)
    {
        if (!self::commentRebuildEnabled()) {
            return;
        }
        $cid = (int) ($feedback->cid ?? 0);
        $status = (string) ($feedback->status ?? '');
        if ($cid > 0 && $status === 'approved') {
            self::enqueue($cid, 'build');
        }
    }

    /**
     * 后台标记评论状态：仅“审核通过”触发重建，待审核 / 垃圾评论不触发
     *
     * @param mixed $comment
     * @param mixed $edit
     * @param mixed $status
     * @return void
     */
    public static function onCommentMark($comment = null, $edit = null, $status = null)
    {
        if (!self::commentRebuildEnabled() || $status !== 'approved') {
            return;
        }
        $cid = is_array($comment) ? (int) ($comment['cid'] ?? 0) : 0;
        if ($cid > 0) {
            self::enqueue($cid, 'build');
        }
    }

    /**
     * 后台删除评论后
     *
     * @param mixed $comment
     * @param mixed $edit
     * @return void
     */
    public static function onCommentFinishDelete($comment = null, $edit = null)
    {
        if (!self::commentRebuildEnabled()) {
            return;
        }
        $cid = is_array($comment) ? (int) ($comment['cid'] ?? 0) : 0;
        if ($cid > 0) {
            self::enqueue($cid, 'build');
        }
    }

    /**
     * 后台回复评论 / 编辑评论后
     *
     * @param mixed $edit
     * @return void
     */
    public static function onCommentChanged($edit = null)
    {
        if (!self::commentRebuildEnabled()) {
            return;
        }
        $cid = (int) ($edit->cid ?? 0);
        if ($cid > 0) {
            self::enqueue($cid, 'build');
        }
    }

    // ---------------------------------------------------------------- 前台钩子

    /**
     * 输出动态渲染标记：只有经过 PHP 动态渲染的页面才会带上这个 meta，用于抓取时校验
     *
     * @param mixed $header
     * @param mixed $archive
     * @return void
     */
    public static function onArchiveHeader($header = null, $archive = null)
    {
        $isSingle = is_object($archive) && method_exists($archive, 'is') && $archive->is('single');
        if ($isSingle && self::commentConfigured()) {
            self::$singleArchive = $archive;
        }

        // 博客首页第 1 页：插入网站身份（WebSite + 发布者）；用输出缓冲确认主题没有自己输出 WebSite
        try {
            if (!$isSingle && is_object($archive) && method_exists($archive, 'is') && $archive->is('index')
                && (!method_exists($archive, 'getCurrentPage') || (int) $archive->getCurrentPage() <= 1)) {
                $tag = self::identityScript();
                if ($tag !== '' && self::$identityTag === '') {
                    self::$identityTag = $tag;
                    @ob_start([__CLASS__, 'filterIdentityOutput']);
                }
            }
        } catch (\Throwable $e) {
            self::log('identity error: ' . $e->getMessage());
        }

        $nonce = isset($_GET[self::NONCE_PARAM]) ? $_GET[self::NONCE_PARAM] : '';
        if (!is_string($nonce) || !preg_match('/^[a-f0-9]{16}$/', $nonce)) {
            return;
        }
        if (is_object($archive) && method_exists($archive, 'is') && !$archive->is('single') && !self::isListArchive($archive)) {
            return;
        }
        echo '<meta name="' . self::NONCE_META . '" content="' . $nonce . '">' . "\n";
    }

    /**
     * 入口钩子：
     * 1. 兜底：Nginx 未配置静态化规则时，由 PHP 直接输出已生成的静态文件；
     * 2. 开启 Garrul 评论后，动态渲染的文章页启动输出缓冲，用于把主题评论区替换为 Garrul 评论组件。
     *
     * @return void
     */
    public static function onIndexBegin()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        try {
            self::watchMetasAction();
            self::maybeScheduleDaily();
        } catch (\Throwable $e) {
            self::log('index begin error: ' . $e->getMessage());
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }

        self::tryServeStatic();

        // 回环抓取请求由 rebuildByCid 在抓取结果上做替换，这里不重复处理
        if (self::commentConfigured() && !self::isFetchRequest()) {
            @ob_start([__CLASS__, 'filterDynamicOutput']);
        }
    }

    /**
     * 兜底：Nginx 未配置静态化规则时，由 PHP 直接输出已生成的静态文件。
     * （此分支仍然经过 PHP，只作为降级方案；配置了 Nginx 规则后请求不会到达这里。）
     * 命中静态文件时直接输出并 exit，未命中时返回，继续 Typecho 动态渲染。
     *
     * @return void
     */
    private static function tryServeStatic(): void
    {
        // 带查询串的请求（评论分页 ?page=2、回复 ?parent=、抓取绕过参数等）一律走动态
        if (!empty($_GET) || !empty($_SERVER['QUERY_STRING'])) {
            return;
        }
        // 已登录用户走动态（便于在文章页看到编辑链接）
        if (Cookie::get('__typecho_uid')) {
            return;
        }
        foreach (array_keys($_COOKIE) as $ck) {
            if (substr((string) $ck, -13) === '__typecho_uid') {
                return;
            }
        }

        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return;
        }
        $path = rawurldecode($path);
        if (strpos($path, '\\') !== false || strpos($path, '..') !== false || strpos($path, '/index.php') !== false) {
            return;
        }
        $path = '/' . trim($path, '/');

        $rel = self::staticRel($path . '/');
        if ($rel === null) {
            return;
        }

        $root = self::staticRoot();
        $file = $root . '/' . $rel;
        $realRoot = realpath($root);
        $realFile = realpath($file);
        if ($realRoot === false || $realFile === false || !is_file($realFile)) {
            return;
        }
        $prefix = rtrim(str_replace('\\', '/', $realRoot), '/') . '/';
        if (strpos(str_replace('\\', '/', $realFile), $prefix) !== 0) {
            return;
        }

        @ignore_user_abort(false);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Jtsr-Served: php-fallback');
        @readfile($realFile);
        exit;
    }

    // ---------------------------------------------------------------- 队列与执行

    /**
     * 加入后台队列（当前请求结束后统一执行）
     *
     * @param int $cid
     * @param string $op build|delete
     * @return void
     */
    private static function enqueue(int $cid, string $op): void
    {
        // 记下文章当前（删除 / 改分类之前）所在的分类、标签和发布时间，之后这些关联页面也要重建
        self::rememberRelated($cid);
        self::$queue[$cid] = $op;
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([__CLASS__, 'runQueue']);
        }
    }

    /**
     * 执行队列：先结束客户端响应（php-fpm），再在后台完成生成/清理
     *
     * @return void
     */
    public static function runQueue(): void
    {
        $queue = self::$queue;
        self::$queue = [];
        if (empty($queue)) {
            return;
        }

        self::finishClientResponse();

        // 未激活 / 已到期：不再生成；改动过的文章和受影响的列表页删掉静态文件，改为动态输出（避免显示旧内容）
        if (!self::licenseActive()) {
            self::runQueueUnlicensed($queue);
            return;
        }

        foreach ($queue as $cid => $op) {
            try {
                if ($op === 'build') {
                    self::rebuildByCid((int) $cid);
                } else {
                    self::removeByCid((int) $cid);
                }
            } catch (\Throwable $e) {
                self::log('queue cid=' . $cid . ' op=' . $op . ' error: ' . $e->getMessage());
            }
        }

        // 文章变动后：重建它前后相邻的文章（“上一篇 / 下一篇”会变），变动前后的位置都算
        $createdAt = self::$createdAt;
        self::$createdAt = [];
        if ((string) self::settings()->rebuild_neighbors !== '0') {
            $neighbors = [];
            foreach ($createdAt as $cid => $before) {
                $times = [$before];
                $row = self::getPostRow((int) $cid);
                if ($row !== null && (int) ($row['created'] ?? 0) !== $before) {
                    $times[] = (int) $row['created'];
                }
                foreach ($times as $t) {
                    foreach (self::neighborIds($t, (int) $cid) as $n) {
                        if (!isset($queue[$n])) {
                            $neighbors[$n] = true;
                        }
                    }
                }
            }
            foreach (array_keys($neighbors) as $n) {
                try {
                    self::rebuildByCid((int) $n);
                } catch (\Throwable $e) {
                    self::log('neighbor cid=' . $n . ' error: ' . $e->getMessage());
                }
            }
        }

        // 文章变动后：重建首页 + 文章变动前后所在的分类、标签页
        $listMids = self::$listMids;
        self::$listMids = [];
        if (!self::listsEnabled() || empty($listMids)) {
            return;
        }
        try {
            $cats = [];
            $tags = [];
            foreach ($listMids as $cid => $before) {
                $after = self::getPostRow((int) $cid) !== null ? self::postListMids((int) $cid) : ['category' => [], 'tag' => []];
                $cats = array_merge($cats, $before['category'], $after['category']);
                $tags = array_merge($tags, $before['tag'], $after['tag']);
            }
            $scope = ['index:0'];
            foreach (array_unique($cats) as $m) {
                $scope[] = 'category:' . (int) $m;
            }
            foreach (array_unique($tags) as $m) {
                $scope[] = 'tag:' . (int) $m;
            }
            self::rebuildLists(self::listTargetsFor($cats, $tags), false, $scope);
        } catch (\Throwable $e) {
            self::log('queue lists error: ' . $e->getMessage());
        }
    }

    /**
     * 未激活 / 已到期时处理队列：只删除，不生成
     *
     * @param array<int,string> $queue
     * @return void
     */
    private static function runQueueUnlicensed(array $queue): void
    {
        self::$createdAt = [];
        $listMids = self::$listMids;
        self::$listMids = [];
        foreach (array_keys($queue) as $cid) {
            try {
                self::removeByCid((int) $cid);
            } catch (\Throwable $e) {
                self::log('queue (unlicensed) cid=' . $cid . ' error: ' . $e->getMessage());
            }
        }
        $cats = [];
        $tags = [];
        foreach ($listMids as $cid => $before) {
            $after = self::getPostRow((int) $cid) !== null ? self::postListMids((int) $cid) : ['category' => [], 'tag' => []];
            $cats = array_merge($cats, $before['category'], $after['category']);
            $tags = array_merge($tags, $before['tag'], $after['tag']);
        }
        self::removeListsUnlicensed($cats, $tags, ['index:0']);
        self::log('license inactive: ' . count($queue) . ' changed post(s) switched to dynamic output');
    }

    /**
     * 未激活 / 已到期时：删除首页和相关分类、标签的列表页静态文件
     *
     * @param int[] $cats
     * @param int[] $tags
     * @param string[] $scope 额外要清理的 "type:mid"（例如已删除的分类）
     * @return void
     */
    private static function removeListsUnlicensed(array $cats, array $tags, array $scope): void
    {
    }

    // ---------------------------------------------------------------- 核心：生成 / 删除

    /**
     * 生成（或重建）指定文章的静态页。
     * 文章不存在、不是文章类型、不是公开状态、带密码时，改为删除静态页。
     *
     * @param int $cid
     * @return bool 是否成功生成
     */
    public static function rebuildByCid(int $cid): bool
    {
        $row = self::getPostRow($cid);
        if ($row === null || !self::isEligible($row)) {
            self::removeByCid($cid);
            return false;
        }

        $options = Helper::options();
        if (empty($options->rewrite)) {
            return self::fail($cid, 'skipped: permanent-link rewrite is disabled', $row);
        }

        $permalink = self::permalink($row);
        if ($permalink === null) {
            return self::fail($cid, 'skipped: cannot build permalink', $row);
        }

        $urlPath = parse_url($permalink, PHP_URL_PATH);
        if (!is_string($urlPath) || $urlPath === '') {
            return self::fail($cid, 'skipped: permalink has no path', $row);
        }
        $rel = self::staticRel($urlPath);
        if ($rel === null) {
            return self::fail($cid, 'skipped: url path outside site prefix: ' . $urlPath, $row);
        }

        $staticRoot = self::staticRoot();
        if (!self::ensureDir($staticRoot)) {
            return self::fail($cid, 'static root is not writable: ' . $staticRoot, $row);
        }
        $target = $staticRoot . '/' . $rel;
        if (!self::ensureDir(dirname($target))) {
            return self::fail($cid, 'cannot create directory for: ' . $target, $row);
        }

        $seal = self::siteSeal();
        if ($seal === '') {
            return self::fail($cid, 'skipped', $row);
        }
        $lock = self::acquireLock();
        if ($lock === null) {
            return self::fail($cid, 'cannot acquire lock in: ' . $staticRoot, $row);
        }

        try {
            $cfg = self::settings();
            $base = trim((string) $cfg->fetch_base);
            if ($base === '') {
                $base = (string) $options->siteUrl;
            }

            $nonce = bin2hex(random_bytes(8));
            $query = self::NONCE_PARAM . '=' . $nonce;
            $fetchUrl = self::buildFetchUrl($base, $urlPath, $query);

            list($code, $body, $error) = self::httpGet($fetchUrl, $cfg);
            $needle = '<meta name="' . self::NONCE_META . '" content="' . $nonce . '">';
            if ($code !== 200 || $body === null || strpos($body, $needle) === false) {
                return self::fail($cid, 'fetch failed: http=' . $code . ' url=' . $fetchUrl . ' err=' . $error, $row);
            }

            $html = self::removeNonceMeta($body, $nonce);
            if ((string) $cfg->structured_data !== '0' && ($row['type'] ?? '') === 'post') {
                $html = self::injectStructuredData($html, $row, $permalink);
            }
            $html = self::injectComments($html, $row, $permalink);
            $html = $html . "\n<!-- typechohub-static cid=" . $cid . ' built=' . time() . " -->\n";
            if (!self::atomicWrite($target, $html)) {
                return self::fail($cid, 'write failed: ' . $target, $row);
            }

            $manifest = self::readManifest();
            $key = (string) $cid;
            $oldRel = isset($manifest['posts'][$key]['rel']) ? (string) $manifest['posts'][$key]['rel'] : null;
            $oldPermalink = isset($manifest['posts'][$key]['permalink']) ? (string) $manifest['posts'][$key]['permalink'] : null;
            $manifest['posts'][$key] = [
                'rel' => $rel,
                'permalink' => $permalink,
                'built_at' => time(),
                'modified' => (int) $row['modified'],
            ];
            self::writeManifest($manifest);
            self::clearFailure($cid);

            if ($oldRel !== null && $oldRel !== $rel) {
                self::deleteRel($oldRel);
            }
            self::cfQueue($permalink);
            if ($oldPermalink !== null && $oldPermalink !== $permalink) {
                self::cfQueue($oldPermalink);
            }
            return true;
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * 从抓取到的 HTML 中移除本次回环抓取用的 nonce meta（只移除与本次 nonce 完全相同的那一个）
     *
     * @param string $html
     * @param string $nonce
     * @return string
     */
    private static function removeNonceMeta(string $html, string $nonce): string
    {
        $needle = '<meta name="' . self::NONCE_META . '" content="' . $nonce . '">';
        return str_replace([$needle . "\n", $needle], '', $html);
    }

    /**
     * 拼出回环抓取地址。
     * 文章永久链接的路径已包含站点子目录（如 /blog/xxx.html），而“抓取基础地址”通常也带子目录
     * （默认就是站点地址 https://example.com/blog），这里避免把 /blog 重复拼成 /blog/blog/。
     *
     * @param string $base 抓取基础地址（站点地址或能访问本站的地址）
     * @param string $urlPath 文章永久链接的路径（含站点子目录）
     * @param string $query 查询串（不带 ?）
     * @return string
     */
    private static function buildFetchUrl(string $base, string $urlPath, string $query): string
    {
        $options = Helper::options();
        $sitePath = trim((string) parse_url((string) $options->siteUrl, PHP_URL_PATH), '/');
        $base = rtrim($base, '/');
        $basePath = trim((string) parse_url($base, PHP_URL_PATH), '/');

        $path = '/' . ltrim($urlPath, '/');
        if ($basePath !== '' && $sitePath !== '') {
            $prefix = '/' . $sitePath;
            if ($path === $prefix || $path === $prefix . '/') {
                $path = '/';
            } elseif (strpos($path, $prefix . '/') === 0) {
                $path = substr($path, strlen($prefix));
            }
        }
        $sep = strpos($path, '?') === false ? '?' : '&';
        return $base . $path . $sep . $query;
    }

    /**
     * 删除指定文章的静态页（如果存在）
     *
     * @param int $cid
     * @return void
     */
    public static function removeByCid(int $cid): void
    {
        self::clearFailure($cid);
        $root = self::staticRoot();
        if (!is_dir($root)) {
            return;
        }
        $lock = self::acquireLock();
        if ($lock === null) {
            return;
        }
        try {
            $manifest = self::readManifest();
            $key = (string) $cid;
            if (!isset($manifest['posts'][$key])) {
                return;
            }
            $rel = isset($manifest['posts'][$key]['rel']) ? (string) $manifest['posts'][$key]['rel'] : '';
            self::cfQueue((string) ($manifest['posts'][$key]['permalink'] ?? ''));
            unset($manifest['posts'][$key]);
            self::writeManifest($manifest);
            if ($rel !== '') {
                self::deleteRel($rel);
            }
        } finally {
            self::releaseLock($lock);
        }
    }

    /**
     * 清空 manifest 中记录的全部静态文件
     *
     * @return int 删除的文件数
     */
    private static function clearAll(): int
    {
        $root = self::staticRoot();
        if (!is_dir($root)) {
            return 0;
        }
        $lock = self::acquireLock();
        if ($lock === null) {
            return 0;
        }
        $count = 0;
        try {
            $manifest = self::readManifest();
            foreach (array_merge(array_values($manifest['posts']), array_values($manifest['lists'])) as $entry) {
                $rel = isset($entry['rel']) ? (string) $entry['rel'] : '';
                if ($rel !== '') {
                    self::deleteRel($rel);
                    $count++;
                }
            }
            self::writeManifest(['version' => 1, 'posts' => [], 'lists' => []]);
            @unlink($root . '/.job.json');
            self::writeStatus(['version' => 1, 'last_run' => null, 'failures' => []]);
        } finally {
            self::releaseLock($lock);
        }
        return $count;
    }

    /**
     * 判断这篇文章是否需要在“仅重建缺失或已过期的”里重建
     *
     * @param array $row
     * @param array $manifest
     * @return bool
     */
    private static function needsRebuild(array $row, array $manifest): bool
    {
        $cid = (int) $row['cid'];
        $key = (string) $cid;
        if (!isset($manifest['posts'][$key])) {
            return true;
        }
        $entry = $manifest['posts'][$key];
        if ((int) ($entry['modified'] ?? -1) !== (int) $row['modified']) {
            return true;
        }
        $rel = isset($entry['rel']) ? (string) $entry['rel'] : '';
        if ($rel === '' || !is_file(self::staticRoot() . '/' . $rel)) {
            return true;
        }
        $permalink = self::permalink($row);
        if ($permalink === null) {
            return true;
        }
        $urlPath = parse_url($permalink, PHP_URL_PATH);
        $newRel = is_string($urlPath) ? self::staticRel($urlPath) : null;
        return $newRel !== $rel;
    }

    // ---------------------------------------------------------------- 结构化数据（JSON-LD）

    /**
     * 在已抓取的 HTML 的 </head> 前插入 BlogPosting + BreadcrumbList 的 JSON-LD
     *
     * @param string $html
     * @param array $row 文章行
     * @param string $permalink 文章永久链接
     * @return string
     */
    private static function injectStructuredData(string $html, array $row, string $permalink): string
    {
        if (!self::renderTrusted()) {
            return $html;
        }
        $graph = self::buildStructuredData($row, $permalink);
        if (empty($graph)) {
            return $html;
        }
        try {
            if (!self::htmlHasFaqPage($html)) {
                $faq = self::buildFaqPage($row, $permalink);
                if ($faq !== null) {
                    $graph[] = $faq;
                }
            }
        } catch (\Throwable $e) {
            self::log('faq cid=' . (int) ($row['cid'] ?? 0) . ' error: ' . $e->getMessage());
        }

        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            return $html;
        }
        // 防止字段内容里的 "</script>" 提前截断脚本
        $json = str_replace('</', '<\/', $json);
        $tag = '<script type="application/ld+json">' . $json . '</script>' . "\n";

        $pos = stripos($html, '</head>');
        if ($pos === false) {
            $pos = stripos($html, '</body>');
        }
        if ($pos === false) {
            return $html;
        }
        return substr($html, 0, $pos) . $tag . substr($html, $pos);
    }

    /**
     * 构建文章页结构化数据节点。
     * 数据来源：
     *  - thumb（自定义文章缩略图）→ image，没有则取正文第一张图
     *  - desc（SEO描述）→ description，没有则依次取 summaryContent（自定义摘要）、excerpt、正文自动摘要
     *  - keywords（SEO关键词）→ keywords，没有则取文章标签
     *  - 标题 / 创建时间 / 修改时间 / 作者 / 分类 / 标签 / 正文字数
     *
     * @param array $row
     * @param string $permalink
     * @return array
     */
    private static function buildStructuredData(array $row, string $permalink): array
    {
        $options = Helper::options();
        $cfg = self::settings();
        $db = Db::get();
        $cid = (int) ($row['cid'] ?? 0);
        if ($cid <= 0) {
            return [];
        }

        $fields = self::postFields($cid);
        $title = self::plainText((string) ($row['title'] ?? ''));
        // 用渲染后的正文（已去掉 [hide] 隐藏内容和短代码），避免 Markdown 符号或隐藏内容进入摘要
        $text = self::renderPostText((string) ($row['text'] ?? ''));
        // 块级标签之间补空格，避免段落、标题文字粘在一起
        $plain = self::plainText((string) preg_replace('#<(?=/?(?:p|h[1-6]|li|br|div|tr|td|th|blockquote|pre)\b)#i', ' <', $text));

        $description = self::plainText(self::firstNonEmpty([
            $fields['desc'] ?? '',
            $fields['summaryContent'] ?? '',
            $fields['excerpt'] ?? '',
            self::excerpt($plain, 130),
        ]));

        $image = self::firstNonEmpty([
            self::absoluteUrl($fields['thumb'] ?? ''),
            self::absoluteUrl(self::firstImage($text)),
        ]);

        $categories = self::postCategories($cid);
        $categoryName = $categories ? trim((string) $categories[0]['name']) : '';

        $keywords = trim((string) ($fields['keywords'] ?? ''));
        if ($keywords === '') {
            $keywords = implode(',', self::postTagNames($cid));
        }

        $homeName = trim((string) $cfg->schema_home_name);
        if ($homeName === '') {
            $homeName = '首页';
        }
        $homeUrl = rtrim(trim((string) $cfg->schema_home_url), '/');
        if ($homeUrl === '') {
            $homeUrl = rtrim(self::siteRootUrl(), '/');
        }
        $homeUrl .= '/';

        $blogName = trim((string) $cfg->schema_blog_name);
        if ($blogName === '') {
            $blogName = '博客';
        }
        $blogUrl = rtrim(trim((string) $cfg->schema_blog_url), '/');
        if ($blogUrl === '') {
            $blogUrl = rtrim((string) $options->siteUrl, '/');
        }
        $blogUrl .= '/';

        // 发布者（组织或个人）与网站：内嵌在 BlogPosting 里，以 @id 与首页输出的同一实体关联
        $identity = self::identityInfo();
        $organization = self::publisherNode(false);

        // ---------------- BlogPosting ----------------
        $article = [
            '@type' => 'BlogPosting',
            '@id' => $permalink . '#article',
            'headline' => $title,
        ];
        if ($description !== '') {
            $article['description'] = $description;
        }
        if ($image !== '') {
            $article['image'] = [
                '@type' => 'ImageObject',
                'url' => $image,
            ];
        }
        $created = (int) ($row['created'] ?? 0);
        $modified = (int) ($row['modified'] ?? 0);
        if ($created > 0) {
            $article['datePublished'] = self::isoDate($created);
        }
        $article['dateModified'] = self::isoDate($modified > 0 ? $modified : $created);

        $authorId = (int) ($row['authorId'] ?? 0);
        if ($authorId > 0) {
            $user = $db->fetchRow(
                $db->select('uid', 'name', 'screenName')->from('table.users')->where('uid = ?', $authorId)->limit(1)
            );
            if (is_array($user)) {
                $authorName = trim((string) ($user['screenName'] ?? ''));
                if ($authorName === '') {
                    $authorName = trim((string) ($user['name'] ?? ''));
                }
                if ($authorName !== '') {
                    $author = ['@type' => 'Person', 'name' => $authorName];
                    $authorUrl = self::authorUrl($authorId);
                    if ($authorUrl !== '') {
                        $author['url'] = $authorUrl;
                    }
                    $article['author'] = $author;
                }
            }
        }
        $article['publisher'] = $organization;
        $article['mainEntityOfPage'] = ['@type' => 'WebPage', '@id' => $permalink];
        $article['isPartOf'] = [
            '@type' => 'WebSite',
            '@id' => self::websiteId(),
            'name' => $identity['siteName'],
            'url' => $homeUrl,
        ];
        $article['inLanguage'] = 'zh-CN';
        if ($categoryName !== '') {
            $article['articleSection'] = $categoryName;
        }
        if ($keywords !== '') {
            $article['keywords'] = $keywords;
        }
        if ($plain !== '') {
            $compact = preg_replace('/\s+/u', '', $plain);
            $article['wordCount'] = function_exists('mb_strlen') && function_exists('mb_substr')
                ? mb_strlen((string) $compact, 'UTF-8')
                : strlen((string) $compact);
        }

        // ---------------- BreadcrumbList ----------------
        // 首页 → 博客 → 父分类… → 当前分类 → 文章标题
        $items = [];
        $items[] = ['@type' => 'ListItem', 'position' => 1, 'name' => $homeName, 'item' => $homeUrl];
        $items[] = ['@type' => 'ListItem', 'position' => 2, 'name' => $blogName, 'item' => $blogUrl];
        foreach (self::categoryTrail($cid) as $cat) {
            $catName = trim((string) $cat['name']);
            if ($catName === '' || empty($cat['permalink'])) {
                continue;
            }
            $items[] = [
                '@type' => 'ListItem',
                'position' => count($items) + 1,
                'name' => $catName,
                'item' => (string) $cat['permalink'],
            ];
        }
        $items[] = [
            '@type' => 'ListItem',
            'position' => count($items) + 1,
            'name' => $title,
            'item' => $permalink,
        ];

        $breadcrumb = [
            '@type' => 'BreadcrumbList',
            '@id' => $permalink . '#breadcrumb',
            'itemListElement' => $items,
        ];

        return [$article, $breadcrumb];
    }

    /**
     * 读取文章自定义字段（table.fields），如 thumb / summaryContent / desc / keywords
     *
     * @param int $cid
     * @return array<string, string>
     */
    private static function postFields(int $cid): array
    {
        $db = Db::get();
        $rows = $db->fetchAll(
            $db->select('name', 'type', 'str_value', 'int_value')
                ->from('table.fields')
                ->where('cid = ?', $cid)
        );
        $fields = [];
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $type = (string) ($row['type'] ?? 'str');
            if ($type === 'int') {
                $fields[$name] = trim((string) ($row['int_value'] ?? ''));
            } elseif ($type === 'float') {
                $fields[$name] = trim((string) ($row['float_value'] ?? ''));
            } else {
                $fields[$name] = trim((string) ($row['str_value'] ?? ''));
            }
        }
        return $fields;
    }

    /**
     * 文章的所有分类，按主题/Typecho 规则排序（order 升序，其次 mid 升序）
     *
     * @param int $cid
     * @return array
     */
    private static function postCategories(int $cid): array
    {
        $db = Db::get();
        $categories = $db->fetchAll(
            $db->select()->from('table.metas')
                ->join('table.relationships', 'table.relationships.mid = table.metas.mid')
                ->where('table.relationships.cid = ?', $cid)
                ->where('table.metas.type = ?', 'category')
        );
        if (!empty($categories)) {
            usort($categories, function ($a, $b) {
                if ($a['order'] == $b['order']) {
                    return ((int) $a['mid']) <=> ((int) $b['mid']);
                }
                return ((int) $a['order']) <=> ((int) $b['order']);
            });
        }
        return $categories;
    }

    /**
     * 文章的主分类及其所有父分类（从顶层到当前分类），每项带 permalink
     *
     * @param int $cid
     * @return array<int, array{mid:int,name:string,permalink:?string}>
     */
    private static function categoryTrail(int $cid): array
    {
        $categories = self::postCategories($cid);
        if (empty($categories)) {
            return [];
        }

        $db = Db::get();
        $rows = $db->fetchAll(
            $db->select('mid', 'parent', 'slug', 'name')->from('table.metas')->where('type = ?', 'category')
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['mid']] = $r;
        }

        $chain = [];
        $current = (int) $categories[0]['mid'];
        $guard = 0;
        while (isset($map[$current]) && $guard++ < 50) {
            array_unshift($chain, $map[$current]);
            $parent = (int) $map[$current]['parent'];
            if ($parent <= 0 || !isset($map[$parent])) {
                break;
            }
            $current = $parent;
        }

        $options = Helper::options();
        $slugs = [];
        $trail = [];
        foreach ($chain as $cat) {
            $slugs[] = (string) $cat['slug'];
            $value = [
                'mid' => (int) $cat['mid'],
                'slug' => urlencode((string) $cat['slug']),
                'directory' => implode('/', array_map('urlencode', $slugs)),
            ];
            $link = null;
            try {
                if (Router::get('category')) {
                    $link = Router::url('category', $value, $options->index);
                }
            } catch (\Throwable $e) {
                $link = null;
            }
            $trail[] = [
                'mid' => (int) $cat['mid'],
                'name' => (string) $cat['name'],
                'permalink' => is_string($link) && $link !== '' && $link !== '#' ? $link : null,
            ];
        }
        return $trail;
    }

    /**
     * 文章的标签名称列表
     *
     * @param int $cid
     * @return string[]
     */
    private static function postTagNames(int $cid): array
    {
        $db = Db::get();
        $rows = $db->fetchAll(
            $db->select('table.metas.name')->from('table.metas')
                ->join('table.relationships', 'table.relationships.mid = table.metas.mid')
                ->where('table.relationships.cid = ?', $cid)
                ->where('table.metas.type = ?', 'tag')
        );
        $names = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }

    /**
     * 作者页链接
     *
     * @param int $uid
     * @return string
     */
    private static function authorUrl(int $uid): string
    {
        try {
            if (!Router::get('author')) {
                return '';
            }
            $url = Router::url('author', ['uid' => $uid], Helper::options()->index);
            return is_string($url) && $url !== '' && $url !== '#' ? $url : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 主站首页地址：站点地址去掉路径部分（如 https://example.com/blog/ → https://example.com/）
     *
     * @return string
     */
    public static function siteRootUrl(): string
    {
        $siteUrl = (string) Helper::options()->siteUrl;
        $parts = parse_url($siteUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return rtrim($siteUrl, '/') . '/';
        }
        $root = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $root .= ':' . $parts['port'];
        }
        return $root . '/';
    }

    /**
     * 把相对地址补全为绝对地址（外链原样返回）
     *
     * @param string $url
     * @return string
     */
    private static function absoluteUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }
        if (strpos($url, '//') === 0) {
            return 'https:' . $url;
        }
        if (strpos($url, '/') === 0) {
            return rtrim(self::siteRootUrl(), '/') . $url;
        }
        return rtrim((string) Helper::options()->siteUrl, '/') . '/' . $url;
    }

    /**
     * 时间戳转带时区的 ISO 8601（如 2026-12-17T06:48:00+08:00）
     *
     * @param int $timestamp
     * @return string
     */
    private static function isoDate(int $timestamp): string
    {
        $offset = (int) \Typecho\Date::$timezoneOffset;
        if ($offset === 0) {
            try {
                $offset = (int) Helper::options()->timezone;
            } catch (\Throwable $e) {
                $offset = 0;
            }
        }
        $sign = $offset < 0 ? '-' : '+';
        $abs = abs($offset);
        try {
            $tz = new \DateTimeZone(sprintf('%s%02d:%02d', $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60)));
            return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz)->format('c');
        } catch (\Throwable $e) {
            return gmdate('c', $timestamp);
        }
    }

    /**
     * HTML 转纯文本
     *
     * @param string $html
     * @return string
     */
    private static function plainText(string $html): string
    {
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string) $text);
    }

    /**
     * 截取摘要
     *
     * @param string $plain
     * @param int $length
     * @return string
     */
    private static function excerpt(string $plain, int $length): string
    {
        if ($plain === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($plain, 'UTF-8') <= $length) {
                return $plain;
            }
            return mb_substr($plain, 0, $length, 'UTF-8') . '…';
        }
        if (strlen($plain) <= $length) {
            return $plain;
        }
        return substr($plain, 0, $length) . '...';
    }

    /**
     * 取第一个非空字符串
     *
     * @param array $values
     * @return string
     */
    private static function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /**
     * 提取正文第一张图片的地址
     *
     * @param string $html
     * @return string
     */
    private static function firstImage(string $html): string
    {
        if (preg_match('/<img\b[^>]*?\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $m)) {
            return html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    // ---------------------------------------------------------------- FAQ 结构化数据（FAQPage）

    /** 触发 FAQ 的 H2 标题（固定，不开放配置） */
    private const FAQ_TITLES = ['常见问题', '常见问题解答', 'faq'];

    /** 至少几组问答才输出 */
    private const FAQ_MIN = 2;

    /** 最多输出几组问答 */
    private const FAQ_MAX = 30;

    /** 单个答案最大字数 */
    private const FAQ_ANSWER_MAX = 1000;

    /**
     * FAQ 结构化数据开关
     *
     * @return bool
     */
    private static function faqEnabled(): bool
    {
        return false;
    }

    /**
     * 把文章原文渲染成 HTML（与 Typecho 一致：Markdown 或自动分段），不经过主题和其它插件
     *
     * @param string $text
     * @return string
     */
    private static function renderPostText(string $text): string
    {
        // 去掉回复可见 / 隐藏内容与短代码，页面上看不到的内容不能进结构化数据
        $text = (string) preg_replace('#\[hide(?:-[a-z]+)?\b[^\]]*\].*?\[/hide(?:-[a-z]+)?\]#is', '', $text);
        $text = (string) preg_replace('#\[(video|audio|bilibili|music|iframe)\b[^\]]*\].*?\[/\1\]#is', '', $text);
        $text = (string) preg_replace('#\[/?[a-z][a-z0-9_-]*(?:\s[^\]]*)?\]#i', '', $text);

        if (strpos($text, '<!--markdown-->') === 0) {
            $body = substr($text, strlen('<!--markdown-->'));
            try {
                return \Utils\Markdown::convert($body);
            } catch (\Throwable $e) {
                return '';
            }
        }
        try {
            $parser = new \Utils\AutoP();
            return $parser->parse($text);
        } catch (\Throwable $e) {
            return $text;
        }
    }

    /**
     * 标题是否为 FAQ 触发词（去标签、去全半角空格、去末尾中英文冒号，不区分大小写）
     *
     * @param string $heading 标题纯文本
     * @return bool
     */
    private static function isFaqHeading(string $heading): bool
    {
        return false;
    }

    /**
     * 从渲染后的正文 HTML 中提取问答：第一个触发 H2 之后，每个 H3 为问题，到下一个 H3 之间为答案；
     * 遇到 H1 / H2 停止。
     *
     * @param string $html
     * @return array<int, array{q:string,a:string}>
     */
    private static function extractFaq(string $html): array
    {
        return [];
    }

    /**
     * 用 DOM 切分 FAQ 区块
     *
     * @param string $html
     * @return array<int, array{0:string,1:string[]}>|null DOM 解析失败时返回 null
     */
    private static function faqBlocksDom(string $html): ?array
    {
        return null;
    }

    /**
     * 节点内部 HTML
     *
     * @param \DOMNode $node
     * @return string
     */
    private static function domInnerHtml(\DOMNode $node): string
    {
        return '';
    }

    /**
     * 没有 DOM 扩展时的兜底：按顶层 h1/h2/h3 标签切分（先去掉代码块，避免误判）
     *
     * @param string $html
     * @return array<int, array{0:string,1:string[]}>
     */
    private static function faqBlocksRegex(string $html): array
    {
        return [];
    }

    /**
     * 答案 HTML 清理：只保留 Google 允许的少量标签（p、br、ul、ol、li、a、strong、b、em、i、h3-h6 转成 p），
     * 代码块保留文字，图片 / 视频 / 脚本去掉，表格转文字；超长截断。
     *
     * @param string $html
     * @return string
     */
    private static function faqAnswerHtml(string $html): string
    {
        return '';
    }

    /**
     * 生成 FAQPage 节点（问答不足 2 组时返回 null）
     *
     * @param array $row
     * @param string $permalink
     * @return array|null
     */
    private static function buildFaqPage(array $row, string $permalink): ?array
    {
        return null;
    }

    /**
     * WebSite 节点的 @id（与主站首页的 WebSite 是同一实体）
     *
     * @return string
     */
    private static function websiteId(): string
    {
        $homeUrl = rtrim(trim((string) self::settings()->schema_home_url), '/');
        if ($homeUrl === '') {
            $homeUrl = rtrim(self::siteRootUrl(), '/');
        }
        return $homeUrl . '/#website';
    }

    /**
     * 页面里是否已有 FAQPage（主题或其它插件输出的），有则不重复输出
     *
     * @param string $html
     * @return bool
     */
    private static function htmlHasFaqPage(string $html): bool
    {
        return true;
    }

    // ---------------------------------------------------------------- 网站身份（WebSite + Organization / Person）

    /**
     * 发布者 / 网站相关设置（带默认值）
     *
     * @return array{type:string,name:string,url:string,logo:string,siteName:string,homeUrl:string,orgId:string}
     */
    private static function identityInfo(): array
    {
        $cfg = self::settings();
        $options = Helper::options();
        $type = (string) $cfg->schema_org_type === 'Person' ? 'Person' : 'Organization';
        $name = trim((string) $cfg->schema_org_name);
        if ($name === '') {
            $name = trim((string) $options->title);
        }
        $url = rtrim(trim((string) $cfg->schema_org_url), '/');
        if ($url === '') {
            $url = rtrim(self::siteRootUrl(), '/');
        }
        $siteName = trim((string) $cfg->schema_site_name);
        if ($siteName === '') {
            $siteName = $name;
        }
        $homeUrl = rtrim(trim((string) $cfg->schema_home_url), '/');
        if ($homeUrl === '') {
            $homeUrl = rtrim(self::siteRootUrl(), '/');
        }
        return [
            'type' => $type,
            'name' => $name,
            'url' => $url,
            'logo' => trim((string) $cfg->schema_org_logo),
            'siteName' => $siteName,
            'homeUrl' => $homeUrl . '/',
            'orgId' => $url . '/#' . ($type === 'Person' ? 'person' : 'organization'),
        ];
    }

    /**
     * 发布者节点（组织或个人）
     *
     * @param bool $full 是否带 sameAs（首页输出时带，文章页内嵌时不带）
     * @return array
     */
    private static function publisherNode(bool $full = false): array
    {
        $id = self::identityInfo();
        $node = [
            '@type' => $id['type'],
            '@id' => $id['orgId'],
            'name' => $id['name'],
            'url' => $id['url'],
        ];
        if ($id['logo'] !== '') {
            $img = ['@type' => 'ImageObject', 'url' => self::absoluteUrl($id['logo'])];
            $node[$id['type'] === 'Person' ? 'image' : 'logo'] = $img;
        }
        if ($full) {
            $same = self::sameAsList();
            if (!empty($same)) {
                $node['sameAs'] = $same;
            }
        }
        return $node;
    }

    /**
     * “网站身份设置”面板顶部的提示：按当前站点说明哪些设置项生效、主站需要用哪些 @id
     *
     * @return string HTML
     */
    private static function identityHintHtml(): string
    {
        return self::proTag(2);
    }
    /**
     * 社交主页链接（每行一个，只要 http(s)）
     *
     * @return string[]
     */
    private static function sameAsList(): array
    {
        return [];
    }

    /**
     * 本插件是否在博客首页输出网站身份
     *
     * @return bool
     */
    private static function identityShouldOutput(): bool
    {
        return false;
    }

    /**
     * 解析“自定义网站身份 JSON-LD”
     *
     * @param string $raw
     * @return array{0:bool,1:?array} [是否填写, 解析结果（格式不对为 null）]
     */
    private static function parseCustomIdentity(string $raw): array
    {
        return [false, null];
    }

    /**
     * 博客首页要插入的网站身份 <script>；不需要输出时返回空字符串
     *
     * @return string
     */
    private static function identityScript(): string
    {
        return '';
    }

    /**
     * 页面里是否已有 WebSite 结构化数据（主题或其它插件输出的）
     *
     * @param string $html
     * @return bool
     */
    private static function htmlHasWebsite(string $html): bool
    {
        return false;
    }

    /**
     * 博客首页输出缓冲回调：插入网站身份（已有 WebSite 时不插入）
     *
     * @param string $buffer
     * @return string
     */
    public static function filterIdentityOutput(string $buffer): string
    {
        return $buffer;
    }

    /**
     * 保存设置前检查：自定义 JSON-LD 格式
     *
     * @param array $settings
     * @return string|null
     */
    public static function configCheck(array $settings)
    {
        $msgs = [];
        [$filled, $data] = self::parseCustomIdentity((string) ($settings['schema_custom_jsonld'] ?? ''));
        if ($filled && $data === null) {
            $msgs[] = _t('设置已保存，但“自定义网站身份 JSON-LD”不是有效的 JSON，首页不会输出它。请检查引号、逗号和括号后重新保存。');
        }
        if (array_key_exists('comment_container', $settings)) {
            $old = '';
            try {
                $old = (string) (Helper::options()->plugin(self::pluginName())->comment_container ?? '');
            } catch (\Throwable $e) {
                $old = '';
            }
            $new = (string) $settings['comment_container'];
            if (self::containerKey($new) !== self::containerKey($old)) {
                $msgs[] = (empty($msgs) ? _t('设置已保存。') : '') . _t('“自定义评论容器”已修改：已生成的静态页要点“重建全部文章”后才会使用新的评论容器。');
            }
        }
        return empty($msgs) ? null : implode(' ', $msgs);
    }

    // ---------------------------------------------------------------- 更新检查

    /** 更新信息地址：GitHub Releases（只发送插件版本号，不发送站点信息） */
    private const UPDATE_URL = 'https://api.github.com/repos/hotbob011/TypechoHub/releases/latest';

    /** 下载地址只允许这些域名及其子域名 */
    private const UPDATE_HOSTS = ['github.com'];

    /** 成功后多久再自动检查（秒） */
    private const UPDATE_TTL = 86400;

    /** 失败后多久再自动重试（秒） */
    private const UPDATE_RETRY = 21600;

    /**
     * 更新检查地址（测试时可用常量 TYPECHOHUB_UPDATE_URL 覆盖）
     *
     * @return string
     */
    private static function updateUrl(): string
    {
        return defined('TYPECHOHUB_UPDATE_URL') ? (string) constant('TYPECHOHUB_UPDATE_URL') : self::UPDATE_URL;
    }

    /**
     * 自动检查更新是否开启
     *
     * @return bool
     */
    private static function updateEnabled(): bool
    {
        return (string) self::settings()->update_check !== '0';
    }

    /**
     * 下载地址是否可信：必须 https，域名为允许的域名或其子域名
     *
     * @param string $url
     * @return bool
     */
    private static function trustedDownloadUrl(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        $host = strtolower((string) $p['host']);
        foreach (self::UPDATE_HOSTS as $allowed) {
            if ($host === $allowed || substr($host, -strlen('.' . $allowed)) === '.' . $allowed) {
                return true;
            }
        }
        return false;
    }

    /**
     * 解析并校验更新接口返回的 JSON（远程内容一律按不可信数据处理）
     *
     * @param string $body
     * @return array|null {latest, changelog, url, released}
     */
    private static function parseUpdateInfo(string $body): ?array
    {
        $d = json_decode($body, true);
        if (!is_array($d)) {
            return null;
        }
        $latest = ltrim(trim((string) ($d['tag_name'] ?? '')), 'vV');
        $latest = (string) preg_replace('/-.*$/', '', $latest);
        if (!preg_match('/^\d{1,4}(\.\d{1,4}){1,3}$/', $latest)) {
            return null;
        }
        $log = is_string($d['body'] ?? null) ? (string) $d['body'] : '';
        $log = str_replace(["\r\n", "\r"], "\n", $log);
        $log = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $log);
        if (function_exists('mb_substr') && mb_strlen($log, 'UTF-8') > 2000) {
            $log = mb_substr($log, 0, 2000, 'UTF-8') . '…';
        }
        $url = trim((string) ($d['html_url'] ?? ''));
        if (!self::trustedDownloadUrl($url)) {
            $url = '';
        }
        $released = substr(trim((string) ($d['published_at'] ?? '')), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $released)) {
            $released = '';
        }
        return ['latest' => $latest, 'changelog' => trim($log), 'url' => $url, 'released' => $released, ];
    }

    /**
     * 请求更新接口（连接 2 秒、总共 3 秒，不跟随跳转，失败静默）
     *
     * @return array{0:?array,1:string} [解析结果, 错误信息]
     */
    private static function fetchUpdateInfo(): array
    {
        $url = self::updateUrl();
        $ua = 'TypechoHub/' . self::VERSION;
        $body = null;
        $code = 0;
        $err = '';
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => $ua,
                CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json'],
                CURLOPT_PROTOCOLS => defined('CURLPROTO_HTTPS') ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : 0,
            ]);
            $r = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = (string) curl_error($ch);
            curl_close($ch);
            $body = $r === false ? null : (string) $r;
        } else {
            $ctx = stream_context_create([
                'http' => ['method' => 'GET', 'timeout' => 3, 'follow_location' => 0, 'ignore_errors' => true, 'header' => "Accept: application/vnd.github+json\r\nUser-Agent: " . $ua . "\r\n"],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $r = @file_get_contents($url, false, $ctx, 0, 262144);
            if (isset($http_response_header[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m)) {
                $code = (int) $m[1];
            }
            $body = $r === false ? null : (string) $r;
            $err = $r === false ? 'request failed' : '';
        }
        if ($body === null || $code !== 200) {
            return [null, $code > 0 ? 'HTTP ' . $code : ($err !== '' ? $err : 'request failed')];
        }
        if (strlen($body) > 262144) {
            return [null, 'response too large'];
        }
        $info = self::parseUpdateInfo($body);
        return $info === null ? [null, 'invalid response'] : [$info, ''];
    }

    /**
     * 读取缓存的更新状态
     *
     * @return array
     */
    private static function updateState(): array
    {
        $st = self::readStatus();
        $u = is_array($st['update'] ?? null) ? $st['update'] : [];
        $u['ignored'] = (string) ($st['update_ignored'] ?? '');
        return $u;
    }

    /**
     * 是否到了自动检查的时间
     *
     * @return bool
     */
    private static function updateDue(): bool
    {
        if (!self::updateEnabled()) {
            return false;
        }
        $u = self::updateState();
        $checked = (int) ($u['checked'] ?? 0);
        if ($checked <= 0) {
            return true;
        }
        $wait = !empty($u['ok']) ? self::UPDATE_TTL : self::UPDATE_RETRY;
        return time() - $checked >= $wait;
    }

    /**
     * 检查一次更新并缓存结果；失败时保留上次成功拿到的版本信息
     *
     * @return array 最新状态
     */
    private static function runUpdateCheck(): array
    {
        [$info, $err] = self::fetchUpdateInfo();
        $status = self::readStatus();
        $old = is_array($status['update'] ?? null) ? $status['update'] : [];
        if ($info !== null) {
            $status['update'] = ['checked' => time(), 'ok' => true, 'error' => ''] + $info;
        } else {
            $status['update'] = ['checked' => time(), 'ok' => false, 'error' => mb_substr($err, 0, 200)]
                + array_intersect_key($old, array_flip(['latest', 'changelog', 'url', 'released']));
        }
        self::writeStatus($status);
        return self::updateState();
    }

    /**
     * 是否有比当前更高的版本
     *
     * @param array $u
     * @return bool
     */
    private static function hasNewVersion(array $u): bool
    {
        $latest = (string) ($u['latest'] ?? '');
        return $latest !== '' && version_compare($latest, self::VERSION, '>');
    }

    /**
     * 设置页顶部的新版本提示条（内容全部转义）
     *
     * @param array $u 更新状态
     * @param bool $manual 手动检查：被忽略的版本也显示，并给出“已是最新”等结果
     * @return string
     */
    private static function updateBannerHtml(array $u, bool $manual = false): string
    {
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        // 手动检查失败：先说明失败，再显示上次拿到的版本信息（如果有）
        if ($manual && empty($u['ok'])) {
            $fail = '<div class="jth-upd is-muted" role="status">' . _t('检查更新失败：%s。不影响插件使用，可以稍后再试。', $esc((string) ($u['error'] ?? ''))) . '</div>';
            return $fail . (self::hasNewVersion($u) ? self::updateBannerHtml($u + ['ok' => true], false) : '');
        }
        $has = self::hasNewVersion($u);
        $latest = (string) ($u['latest'] ?? '');
        if (!$has || (!$manual && $latest === (string) ($u['ignored'] ?? ''))) {
            if (!$manual) {
                return '';
            }
            if (empty($u['ok'])) {
                return '<div class="jth-upd is-muted" role="status">' . _t('检查更新失败：%s。不影响插件使用，可以稍后再试。', $esc((string) ($u['error'] ?? ''))) . '</div>';
            }
            return '<div class="jth-upd is-ok" role="status">' . _t('已是最新版本（V%s）。', $esc(self::VERSION)) . '</div>';
        }
        $html = '<div class="jth-upd" role="status">'
            . '<div class="jth-upd-head"><strong>' . _t('TypechoHub 有新版本：V%s', $esc($latest)) . '</strong>'
            . ((string) ($u['released'] ?? '') !== '' ? '<span class="jth-upd-date">' . _t('发布于 %s', $esc((string) $u['released'])) . '</span>' : '')
            . '<span class="jth-upd-cur">' . _t('当前 V%s', $esc(self::VERSION)) . '</span></div>';
        if ((string) ($u['changelog'] ?? '') !== '') {
            $html .= '<div class="jth-upd-log">' . nl2br($esc((string) $u['changelog'])) . '</div>';
        }
        $html .= '<div class="jth-upd-act">'
            . '<a class="btn btn-s primary" href="' . $esc((string) (($u['url'] ?? '') !== '' ? $u['url'] : 'https://github.com/hotbob011/TypechoHub/releases')) . '" target="_blank" rel="noopener noreferrer">' . _t('到 GitHub 下载') . '</a> ';
        $html .= '<button type="button" class="btn btn-s" data-jth-upd-ignore="' . $esc($latest) . '">' . _t('忽略此版本') . '</button>'
            . '<div class="jth-upd-msg" role="status" aria-live="polite"></div>'
            . '<span class="jth-upd-tip">' . _t('下载后覆盖 usr/plugins/TypechoHub/ 里的文件，再点一次“保存设置”（设置会保留）。收费版支持后台一键更新。') . '</span>'
            . '</div></div>';
        return $html;
    }

    /**
     * 设置页的更新检查接口：auto（到期才查）/ check（立即查）/ ignore（忽略某个版本）
     *
     * @return void
     */
    private static function handleUpdateRequest(): void
    {
        $op = isset($_GET['jtsr_update']) ? (string) $_GET['jtsr_update'] : '';
        if (!in_array($op, ['auto', 'check', 'ignore'], true)) {
            return;
        }
        $token = isset($_GET['_']) ? (string) $_GET['_'] : '';
        if (!hash_equals(Security::alloc()->getToken('typechohub-update'), $token)) {
            self::jsonOut(['error' => _t('安全校验失败，请刷新页面后重试')], 403);
        }
        if ($op === 'ignore') {
            $v = isset($_GET['v']) ? (string) $_GET['v'] : '';
            if (preg_match('/^\d{1,4}(\.\d{1,4}){1,3}$/', $v)) {
                $status = self::readStatus();
                $status['update_ignored'] = $v;
                self::writeStatus($status);
            }
            self::jsonOut(['ok' => true, 'html' => '']);
        }
        if ($op === 'auto' && !self::updateDue()) {
            $u = self::updateState();
            self::jsonOut(['ok' => true, 'skipped' => true, 'html' => self::updateBannerHtml($u)]);
        }
        $u = self::runUpdateCheck();
        self::jsonOut(['ok' => !empty($u['ok']), 'has' => self::hasNewVersion($u), 'html' => self::updateBannerHtml($u, $op === 'check')]);
    }

    /**
     * 顶部栏里的更新提示容器、“检查更新”按钮与脚本
     *
     * @return array{0:string,1:string,2:string} [版本号旁的按钮 HTML, 提示条容器 HTML, 脚本]
     */
    private static function updateUi(): array
    {
        $u = self::updateState();
        $badge = self::hasNewVersion($u) ? '<span class="jth-upd-dot" title="' . htmlspecialchars(_t('有新版本'), ENT_QUOTES, 'UTF-8') . '">' . _t('有新版本') . '</span>' : '';
        $btn = $badge . '<button type="button" class="jth-upd-btn" id="jth-upd-check">' . _t('立即检查更新') . '</button>';
        $box = '<div class="jth-star">' . _t('⭐ 觉得好用，请到 <a href="%s" target="_blank" rel="noopener">GitHub</a> 点 <b>Star</b> 支持；想第一时间收到新开放的功能，请点 <b>Watch → Custom → Releases</b>。', 'https://github.com/hotbob011/TypechoHub') . '</div><div id="jth-ntc-box"></div><div id="jth-upd-box">' . self::updateBannerHtml($u) . '</div>';
        $cfg = [
            'url' => Common::url('options-plugin.php?config=' . self::pluginName(), (string) Helper::options()->adminUrl),
            'token' => Security::alloc()->getToken('typechohub-update'),
            'auto' => self::updateDue(),
            'checking' => _t('正在检查…'),
            'fail' => _t('检查更新失败，请稍后再试。'),
            'badge' => _t('有新版本'),
            'installing' => _t('正在下载并校验新版本，请不要关闭页面…'),
            'confirmInstall' => _t('确定现在更新吗？会先自动备份当前版本到静态目录的 .plugin-backup 里。'),
            'manual' => _t('可以点“手动下载”。'),
        ];
        $json = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $js = '(function(){var C=' . $json . ';'
            . 'function q(op,extra){return fetch(C.url+"&jtsr_update="+op+"&_="+encodeURIComponent(C.token)+(extra||""),{credentials:"same-origin",headers:{"Accept":"application/json"}}).then(function(r){return r.json();});}'
            . 'function box(){return document.getElementById("jth-upd-box");}'
            . 'function show(h){var b=box();if(b){b.innerHTML=h||"";}}'
            . 'function ntc(h){var b=document.getElementById("jth-ntc-box");if(b&&typeof h==="string"){b.innerHTML=h;}}'
            . 'document.addEventListener("click",function(e){var t=e.target;if(!t||!t.getAttribute){return;}'
            . 'var nid=t.getAttribute("data-jth-ntc-dismiss");if(nid){e.preventDefault();var card=t.closest?t.closest(".jth-ntc"):null;if(card&&!/is-security/.test(card.className)){card.parentNode.removeChild(card);}q("dismiss","&id="+encodeURIComponent(nid)).then(function(d){if(d){ntc(d.notices);}}).catch(function(){});return;}'
            . 'var v=t.getAttribute("data-jth-upd-ignore");if(v){e.preventDefault();q("ignore","&v="+encodeURIComponent(v)).then(function(){show("");var d=document.querySelector(".jth-upd-dot");if(d){d.parentNode.removeChild(d);}}).catch(function(){show("");});return;}'
            . 'if(t.getAttribute("data-jth-upd-install")){e.preventDefault();if(!confirm(C.confirmInstall)){return;}var m=t.parentNode.querySelector(".jth-upd-msg");t.disabled=true;if(m){m.textContent=C.installing;m.className="jth-upd-msg";}'
            . 'fetch(C.url+"&jtsr_update=install&_="+encodeURIComponent(C.token),{method:"POST",credentials:"same-origin",headers:{"Accept":"application/json"}}).then(function(r){return r.json();})'
            . '.then(function(d){if(m){m.textContent=(d.message||d.error||C.fail)+(d.ok||!d.fallback?"":" "+C.manual);m.className="jth-upd-msg "+(d.ok?"is-ok":"is-bad");}if(!d.ok){t.disabled=false;}})'
            . '.catch(function(){if(m){m.textContent=C.fail;m.className="jth-upd-msg is-bad";}t.disabled=false;});return;}'
            . 'if(t.id==="jth-upd-check"){e.preventDefault();t.disabled=true;var old=t.textContent;t.textContent=C.checking;'
            . 'q("check").then(function(d){show(d.html);ntc(d.notices);dot(!!d.has);}).catch(function(){show(\'<div class="jth-upd is-muted" role="status">\'+C.fail+"</div>");}).then(function(){t.disabled=false;t.textContent=old;});}});'
            . 'function dot(on){var d=document.querySelector(".jth-upd-dot"),b=document.getElementById("jth-upd-check");if(on&&!d&&b){d=document.createElement("span");d.className="jth-upd-dot";d.textContent=C.badge;b.parentNode.insertBefore(d,b);}if(!on&&d){d.parentNode.removeChild(d);}}'
            . 'if(C.auto&&window.fetch){setTimeout(function(){q("auto").then(function(d){if(d&&d.html){show(d.html);}if(d){ntc(d.notices);}if(d&&d.has){dot(true);}}).catch(function(){});},300);}'
            . '})();';
        return [$btn, $box, '<script>' . $js . '</script>'];
    }

    // ---------------------------------------------------------------- 免费版

    /**
     * 免费版：不需要授权，生成静态页不做授权核对
     *
     * @return bool
     */
    private static function licenseActive(): bool
    {
        return true;
    }

    /**
     * 免费版：固定返回 16 位标记，生成流程照常进行
     *
     * @return string
     */
    private static function siteSeal(): string
    {
        return 'free000000000000';
    }

    /**
     * 免费版：结构化数据照常输出
     *
     * @return bool
     */
    private static function renderTrusted(): bool
    {
        return true;
    }

    /**
     * 免费版：没有授权，也就不存在“授权被篡改”
     *
     * @return bool
     */
    private static function licenseTampered(): bool
    {
        return false;
    }

    /**
     * 免费版：重建前不需要联网核对授权
     *
     * @return array{0:bool,1:string}
     */
    private static function licenseCheckForRebuild(): array
    {
        return [true, ''];
    }

    /**
     * 收费功能的提示文字
     *
     * @param int $stage 计划开放的免费版阶段（99 = 收费版专属）
     * @return string
     */
    private static function proText(int $stage): string
    {
        return $stage >= 99
            ? _t('这是收费版专属功能。')
            : _t('这是收费版功能，免费版会在后续更新中开放。');
    }

    /**
     * 收费功能的锁定标签（HTML）
     *
     * @param int $stage
     * @return string
     */
    private static function proTag(int $stage): string
    {
        $link = '<a href="https://oldleo.com/typechohub/" target="_blank" rel="noopener">' . ($stage >= 99 ? _t('了解收费版') : _t('现在就用')) . '</a>';
        return '<span class="jth-pro-tag">🔒 ' . ($stage >= 99 ? _t('收费版专属') : _t('收费版功能 · 免费版将在后续更新中开放')) . ' · ' . $link . '</span>';
    }

    /**
     * 把收费功能的设置项变成只读展示：不能修改，也不会被保存
     *
     * @param Form $form
     * @param array<string,int> $names 设置项 => 开放阶段
     * @return void
     */
    private static function lockInputs(Form $form, array $names): void
    {
        foreach ($names as $name => $stage) {
            try {
                $el = $form->getInput($name);
            } catch (\Throwable $e) {
                continue;
            }
            if (!is_object($el)) {
                continue;
            }
            // 评论系统：只锁第三方选项，“Typecho 原生评论”照常可选
            $partial = $name === 'comment_system';
            foreach ($el->inputs as $in) {
                if ($partial && (string) $in->getAttribute('value') === '0') {
                    continue;
                }
                $in->setAttribute('disabled', 'disabled');
            }
            if (!$partial) {
                $el->setAttribute('class', 'typecho-option jth-lockrow');
            }
            $tag = new Layout('div', ['class' => 'jth-pro-line']);
            $tag->html(self::proTag($stage));
            $el->container($tag);
        }
    }

    /**
     * 免费版与收费版功能对比（原“授权激活”标签）
     *
     * @return Layout
     */
    private static function upgradePanel(): Layout
    {
        $rows = [[_t('文章页静态化 + 自动重建 / 删除'), 'yes'], [_t('维护面板（重建全部 / 重建缺失 / 清空）'), 'yes'], [_t('Nginx 伪静态规则生成 + 环境检测'), 'yes'], [_t('BlogPosting + 面包屑结构化数据'), 'yes'], [_t('相邻文章、分类 / 标签变动联动重建'), 'yes'], [_t('Typecho 原生评论 + 评论变动重建'), 'yes'], [_t('设置导出 / 导入'), 'yes'], [_t('Cloudflare 缓存自动清除'), 'later'], [_t('独立页面静态化'), 'later'], [_t('网站身份（WebSite + 组织 / 个人）'), 'later'], [_t('单篇文章「不生成静态页」开关'), 'later'], [_t('FAQ 结构化数据（FAQPage）'), 'later'], [_t('第三方评论（Garrul / Waline / Twikoo / Artalk / Giscus / 自定义代码）'), 'later'], [_t('首页 / 分类 / 标签列表页静态化（含分页）'), 'pro'], [_t('每天自动整站重建'), 'pro'], [_t('一键更新（自动下载、校验、备份）'), 'pro'], [_t('QQ 群售后支持'), 'pro']];
        $html = '<div class="jth-up"><h4>' . _t('免费版与收费版') . '</h4>'
            . '<table><tr><th>' . _t('功能') . '</th><th class="c">' . _t('免费版') . '</th><th class="c">' . _t('收费版') . '</th></tr>';
        foreach ($rows as $r) {
            $html .= '<tr><td>' . htmlspecialchars($r[0], ENT_QUOTES, 'UTF-8') . '</td><td class="c ' . ($r[1] === 'yes' ? 'yes">✔' : 'no">' . ($r[1] === 'pro' ? _t('收费版专属') : _t('后续开放'))) . '</td><td class="c yes">✔</td></tr>';
        }
        $html .= '</table><h4>' . _t('怎么升级到收费版') . '</h4><ol>'
            . '<li>' . _t('在 <a href="%s" target="_blank" rel="noopener">oldleo.com/typechohub</a> 购买卡密（也可以先免费体验 30 天）。', 'https://oldleo.com/typechohub/') . '</li>'
            . '<li>' . _t('下载收费版安装包，直接覆盖 <code>usr/plugins/TypechoHub/</code>，<b>不用停用插件，原来的设置全部保留</b>。') . '</li>'
            . '<li>' . _t('回到这个页面，在「授权激活」里填卡密，然后点「重建全部文章」。') . '</li></ol>'
            . '<p style="margin:10px 0 0"><a class="btn primary" href="https://oldleo.com/typechohub/" target="_blank" rel="noopener">' . _t('了解收费版 / 免费体验') . '</a></p></div>';
        $box = new Layout('div', ['class' => 'jth-lic-wrap', 'data-jth-pane-target' => 'license']);
        $box->html($html);
        return $box;
    }

    // ---------------------------------------------------------------- 设置导出 / 导入（JSON 文件，保存在用户自己电脑上）

    /** 与服务器 / 路径有关的设置：导入时默认保留本站当前值 */
    private const SITE_BOUND_SETTINGS = ['static_root', 'fetch_base'];

    /** 密钥类设置：默认不导出 */
    private const SECRET_SETTINGS = ['cf_api_token'];

    /**
     * 当前设置转成数组（只包含插件认识的设置项）
     *
     * @return array<string,string>
     */
    private static function settingsArray(): array
    {
        $out = [];
        try {
            $saved = Helper::options()->plugin(self::pluginName());
        } catch (\Throwable $e) {
            return $out;
        }
        foreach (array_keys(self::settingDefaults()) as $k) {
            $v = $saved->$k ?? null;
            if ($v !== null) {
                $out[$k] = is_scalar($v) ? (string) $v : '';
            }
        }
        return $out;
    }

    /**
     * 导出设置为 JSON 文件下载
     *
     * @param bool $withSecrets 是否包含 Cloudflare 令牌等密钥
     * @return void
     */
    private static function exportSettings(bool $withSecrets): void
    {
        $settings = self::settingsArray();
        if (!$withSecrets) {
            foreach (self::SECRET_SETTINGS as $k) {
                unset($settings[$k]);
            }
        }
        $data = [
            'plugin' => 'TypechoHub',
            'format' => 1,
            'version' => self::VERSION,
            'exported_at' => date('c'),
            'site' => (string) Helper::options()->siteUrl,
            'with_secrets' => $withSecrets,
            'settings' => $settings,
        ];
        $json = (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $host = preg_replace('/[^A-Za-z0-9.-]/', '', (string) parse_url((string) Helper::options()->siteUrl, PHP_URL_HOST));
        $name = 'TypechoHub-settings-' . ($host !== '' ? $host . '-' : '') . date('Ymd-His') . '.json';
        try {
            Response::getInstance()->setStatus(200);
        } catch (\Throwable $e) {
            // 忽略
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $name . '"');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
        }
        echo $json;
        exit;
    }

    /**
     * 校验导入的 JSON，返回要保存的设置
     *
     * @param string $raw
     * @param bool $keepSiteBound 保留本站的静态目录、抓取地址
     * @return array{0:?array,1:string,2:array} [设置, 错误, 提示信息]
     */
    private static function prepareImport(string $raw, bool $keepSiteBound): array
    {
        if ($raw === '' || strlen($raw) > 262144) {
            return [null, _t('文件为空或超过 256 KB。'), []];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || ($data['plugin'] ?? '') !== 'TypechoHub' || !is_array($data['settings'] ?? null)) {
            return [null, _t('这不是 TypechoHub 导出的设置文件。'), []];
        }
        $known = self::settingDefaults();
        $current = self::settingsArray() + $known;
        $new = $current;
        $applied = 0;
        $skipped = [];
        foreach ($data['settings'] as $k => $v) {
            if (!is_string($k) || !array_key_exists($k, $known)) {
                $skipped[] = (string) $k;
                continue;
            }
            if (!is_scalar($v) && $v !== null) {
                $skipped[] = $k;
                continue;
            }
            $v = (string) $v;
            if (strlen($v) > 65536) {
                $skipped[] = $k;
                continue;
            }
            if ($keepSiteBound && in_array($k, self::SITE_BOUND_SETTINGS, true)) {
                continue;
            }
            $new[$k] = $v;
            $applied++;
        }
        $notes = [];
        if (!empty($skipped)) {
            $notes[] = _t('忽略了 %d 个本版本不认识的设置项。', count($skipped));
        }
        if (empty($data['with_secrets'])) {
            $notes[] = _t('文件里不含 Cloudflare API 令牌，已保留本站原来的令牌。');
        }
        if ($keepSiteBound) {
            $notes[] = _t('静态目录和抓取地址保留了本站当前的值。');
        }
        if (isset($data['version']) && is_string($data['version']) && version_compare($data['version'], self::VERSION, '>')) {
            $notes[] = _t('设置文件来自更新的版本 V%s，部分设置可能不适用于当前 V%s。', $data['version'], self::VERSION);
        }
        return [$new, '', array_merge([_t('已导入 %d 项设置。', $applied)], $notes)];
    }

    /**
     * 设置导入接口（浏览器读取 JSON 文件后 POST 过来）
     *
     * @return void
     */
    private static function handleSettingsRequest(): void
    {
        $op = isset($_GET['jtsr_settings']) ? (string) $_GET['jtsr_settings'] : '';
        if ($op !== 'import') {
            return;
        }
        $token = isset($_GET['_']) ? (string) $_GET['_'] : '';
        if (!hash_equals(Security::alloc()->getToken('typechohub-settings'), $token)) {
            self::jsonOut(['error' => _t('安全校验失败，请刷新页面后重试')], 403);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::jsonOut(['error' => 'POST only'], 405);
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, 262145);
        $keep = !isset($_GET['keep']) || (string) $_GET['keep'] !== '0';
        [$settings, $err, $notes] = self::prepareImport($raw, $keep);
        if ($settings === null) {
            self::jsonOut(['error' => $err], 400);
        }
        try {
            \Widget\Plugins\Edit::configPlugin(self::pluginName(), $settings);
        } catch (\Throwable $e) {
            self::log('import settings error: ' . $e->getMessage());
            self::jsonOut(['error' => _t('保存失败：%s', $e->getMessage())], 500);
        }
        self::jsonOut(['ok' => true, 'message' => implode(' ', $notes) . ' ' . _t('建议点“重建全部文章”让新设置生效。')]);
    }

    /**
     * “其它设置”里的导出 / 导入区块
     *
     * @return string
     */
    private static function settingsIoHtml(): string
    {
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $security = Security::alloc();
        $admin = (string) Helper::options()->adminUrl;
        $base = Common::url('options-plugin.php?config=' . self::pluginName(), $admin);
        $exp = $security->getTokenUrl($base . '&jtsr_action=export_settings');
        $expS = $security->getTokenUrl($base . '&jtsr_action=export_settings&secrets=1');
        $cfg = json_encode([
            'url' => $base . '&jtsr_settings=import&_=' . rawurlencode($security->getToken('typechohub-settings')),
            'pick' => _t('请先选择设置文件'),
            'big' => _t('文件超过 256 KB'),
            'busy' => _t('正在导入…'),
            'fail' => _t('导入失败'),
            'confirm' => _t('导入会覆盖当前设置，确定继续吗？'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $js = '(function(){var C=' . $cfg . ';var b=document.getElementById("jth-io-import");if(!b){return;}'
            . 'var f=document.getElementById("jth-io-file"),k=document.getElementById("jth-io-keep"),m=document.getElementById("jth-io-msg");'
            . 'function say(t,bad){m.textContent=t;m.className="jth-io-msg"+(bad?" is-bad":" is-ok");}'
            . 'b.addEventListener("click",function(e){e.preventDefault();var file=f.files&&f.files[0];if(!file){say(C.pick,true);return;}'
            . 'if(file.size>262144){say(C.big,true);return;}if(!confirm(C.confirm)){return;}'
            . 'var r=new FileReader();r.onload=function(){b.disabled=true;say(C.busy,false);'
            . 'fetch(C.url+"&keep="+(k.checked?"1":"0"),{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json"},body:String(r.result)})'
            . '.then(function(res){return res.json();}).then(function(d){if(d&&d.ok){say(d.message,false);setTimeout(function(){location.reload();},2500);}else{say(C.fail+"："+((d&&d.error)||""),true);b.disabled=false;}})'
            . '.catch(function(){say(C.fail,true);b.disabled=false;});};r.readAsText(file);});})();';
        return '<div class="jth-cf-box jth-io-box"><h4>' . _t('备份设置（导出 / 导入）') . '</h4>'
            . '<p>' . _t('把本插件的全部设置导出为一个 JSON 文件保存在你自己的电脑上；重装 Typecho、搬家到新服务器、或升级时“禁用再启用”插件（Typecho 禁用插件会清空插件设置）之后，导入这个文件即可恢复，不用重新填写。导出、导入都不会改动数据库里插件设置以外的任何内容。') . '</p>'
            . '<p><a class="btn btn-s" href="' . $esc($exp) . '">' . _t('导出设置') . '</a> '
            . '<a class="btn btn-s" href="' . $esc($expS) . '">' . _t('导出设置（含 Cloudflare 令牌）') . '</a> '
            . '<span class="jth-cf-hint">' . _t('含令牌的文件请妥善保存，不要发给别人。') . '</span></p>'
            . '<p class="jth-io-row"><input type="file" id="jth-io-file" accept=".json,application/json"> '
            . '<label><input type="checkbox" id="jth-io-keep" checked> ' . _t('保留本站的静态目录和抓取地址（搬家到新服务器时建议勾选）') . '</label></p>'
            . '<p><button type="button" class="btn btn-s" id="jth-io-import">' . _t('导入设置') . '</button> <span id="jth-io-msg" class="jth-io-msg" role="status" aria-live="polite"></span></p>'
            . '</div><script>' . $js . '</script>';
    }

    // ---------------------------------------------------------------- 卸载

    /**
     * 删除插件生成的全部数据：manifest 里记录的静态文件、内部状态文件；静态目录空了就一并删除
     *
     * @return int 删除的静态文件数
     */
    private static function purgeAllData(): int
    {
        $count = self::clearAll();
        $root = self::staticRoot();
        foreach ([self::MANIFEST_FILE, self::STATUS_FILE, '.license.json', '.runlog.json', '.job.json', '.job.lock', '.daily.lock', self::LOCK_FILE] as $f) {
            if (is_file($root . '/' . $f)) {
                @unlink($root . '/' . $f);
            }
        }
        if (is_dir($root)) {
            $items = @scandir($root);
            if (is_array($items) && count($items) <= 2) {
                @rmdir($root);
            }
        }
        return $count;
    }

    // ---------------------------------------------------------------- Cloudflare 缓存清除

    /**
     * Cloudflare 缓存清除是否已开启且填写完整
     *
     * @return bool
     */
    private static function cfEnabled(): bool
    {
        return false;
    }

    /**
     * 区域 ID（32 位十六进制）
     *
     * @return string
     */
    private static function cfZoneId(): string
    {
        $zone = strtolower(trim((string) self::settings()->cf_zone_id));
        return preg_match('/^[0-9a-f]{32}$/', $zone) ? $zone : '';
    }

    /**
     * 站内路径 → 完整网址（用站点地址的协议和域名）
     *
     * @param string $path
     * @return string
     */
    private static function cfAbsUrl(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        $origin = self::urlOrigin((string) Helper::options()->siteUrl);
        return $origin === '' ? '' : $origin . '/' . ltrim($path, '/');
    }

    /**
     * 记下需要清除 Cloudflare 缓存的网址，请求结束时统一清除
     *
     * @param string $urlOrPath 完整网址或站内路径
     * @return void
     */
    private static function cfQueue(string $urlOrPath): void
    {
    }

    /**
     * 请求结束时：按网址清除（每次最多 100 个）
     *
     * @return void
     */
    public static function cfFlush(): void
    {
    }

    /**
     * 清除整个博客的缓存（整站重建、清空静态文件后用）：
     * 博客装在子目录时按前缀清除（只清该目录），装在域名根目录时按主机名清除。
     * 失败时退回按网址清除（最多 20 批）。
     *
     * @return void
     */
    private static function cfPurgeSite(): void
    {
    }

    /**
     * 调用 Cloudflare purge_cache 接口
     *
     * @param array $payload files / prefixes / hosts
     * @return array{0:bool,1:string} [是否成功, 错误信息]
     */
    private static function cfPurge(array $payload): array
    {
        return [false, 'disabled'];
    }

    /**
     * 记录最近一次清除结果（写入 .status.json）
     *
     * @param string $mode files|prefix|host|test
     * @param int $count
     * @param bool $ok
     * @param string $error
     * @return void
     */
    private static function cfRecord(string $mode, int $count, bool $ok, string $error): void
    {
    }

    /**
     * 后台“测试连接”：清除本站首页一个网址，验证区域 ID 与令牌权限
     *
     * @return array{0:bool,1:string}
     */
    private static function cfTest(): array
    {
        return [false, self::proText(1)];
    }

    /**
     * “其它设置”里 Cloudflare 的说明、最近一次结果和测试按钮
     *
     * @return string
     */
    private static function cfPanelHtml(): string
    {
        return '<div class="jth-cf-box"><h4>' . _t('Cloudflare 缓存清除') . '</h4><p>' . self::proTag(1) . '</p><p class="jth-cf-hint">' . _t('如果你在 Cloudflare 里开了“缓存全部 HTML”，改完文章后请到 Cloudflare 后台手动清除缓存。') . '</p></div>';
    }

    // ---------------------------------------------------------------- 评论系统（原生 / Garrul / Waline / Twikoo / Artalk / Giscus / 自定义代码）

    /**
     * 当前插件目录名（Typecho 以插件目录名作为插件标识）
     *
     * @return string
     */
    private static function pluginName(): string
    {
        return basename(str_replace('\\', '/', __DIR__));
    }

    /**
     * Garrul 评论配置：未开启或 Worker 地址无效时返回 null
     *
     * @return array{api:string,lazy:bool,ssr:bool}|null
     */
    private static function garrulSettings(): ?array
    {
        return null;
    }

    /**
     * 当前选择的评论系统：0 原生 / 1 Garrul / 2 Waline / 3 Twikoo / 4 Artalk / 5 Giscus / 6 自定义代码
     *
     * @return string
     */
    private static function commentSystem(): string
    {
        return '0';
    }

    /**
     * 非 Garrul 评论系统的懒加载开关
     *
     * @return bool
     */
    private static function commentLazyEnabled(): bool
    {
        return false;
    }

    /**
     * 校验并规范化 http(s) 地址；无效返回空串
     *
     * @param string $url
     * @return string
     */
    private static function validHttpUrl(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if ($url === '' || !preg_match('#^https?://[^\s"\'<>]+$#i', $url)) {
            return '';
        }
        return $url;
    }

    /**
     * 当前评论系统配置是否完整（决定是否替换主题评论区）
     *
     * @return bool
     */
    private static function commentConfigured(): bool
    {
        return false;
    }

    /**
     * 是否为回环抓取请求（带合法 nonce 参数）
     *
     * @return bool
     */
    private static function isFetchRequest(): bool
    {
        $nonce = isset($_GET[self::NONCE_PARAM]) ? $_GET[self::NONCE_PARAM] : '';
        return is_string($nonce) && preg_match('/^[a-f0-9]{16}$/', $nonce) === 1;
    }

    /**
     * 把已抓取的静态 HTML 里的主题评论区替换为当前评论系统的组件
     *
     * @param string $html
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function injectComments(string $html, array $row, string $permalink): string
    {
        return $html;
    }

    /**
     * 按当前评论系统生成评论区块（含 #comments 容器）；原生评论或配置不完整时返回空串
     *
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function buildCommentBlock(array $row, string $permalink, bool $ssr = false): string
    {
        return '';
    }

    /**
     * 评论组件可用的文章信息：cid / url / path / title / slug
     *
     * @param array $row
     * @param string $permalink
     * @return array{cid:int,url:string,path:string,title:string,slug:string}
     */
    private static function commentContext(array $row, string $permalink): array
    {
        return [];
    }

    /**
     * 编码为 JS 字符串字面量（安全用于 <script> 内）
     *
     * @param string $value
     * @return string
     */
    private static function jsString(string $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return is_string($encoded) ? $encoded : '""';
    }

    /**
     * 把评论组件 HTML 包进统一的 #comments 容器。
     * 懒加载时把组件放进 <template>，滚动到评论区附近（或 URL 带评论锚点）时再插入文档并执行其中的脚本。
     *
     * @param string $inner
     * @param bool $lazy
     * @return string
     */
    private static function wrapPresetBlock(string $inner, bool $lazy): string
    {
        return '';
    }

    /**
     * 通用评论懒加载脚本（配合 <template id="jth-comment-tpl">）
     *
     * @return string
     */
    private static function templateLazyScript(): string
    {
        return '';
    }

    /** Waline 前端默认资源目录（国内镜像，跟随 v3 最新版） */
    const WALINE_CDN_DEFAULT = 'https://registry.npmmirror.com/@waline/client/3/files/dist';

    /** Waline 前端备用资源目录（默认地址加载失败时使用） */
    const WALINE_CDN_FALLBACK = 'https://unpkg.com/@waline/client@v3/dist';

    /** Waline 表情包（国内镜像）。默认的 unpkg 在国内常加载失败，表情无法转换成图片 */
    const WALINE_EMOJI_SETS = [
        'https://registry.npmmirror.com/@waline/emojis/1.4.0/files/weibo',
        'https://registry.npmmirror.com/@waline/emojis/1.4.0/files/tieba',
    ];

    /**
     * Waline 评论块
     *
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function buildWalineBlock(array $row, string $permalink, bool $ssr = false): string
    {
        return '';
    }

    /**
     * 修复 Waline Cloudflare Worker 版的表情显示（浏览器端）。
     *
     * Waline 前端提交评论前会把表情转成 <img class="wl-emoji" ...>；Worker 版服务端渲染
     * Markdown 时强制禁用 HTML（html:false，无法通过配置打开），图片代码被转义成文字，
     * 引号还会被排版成中文弯引号。这里在评论渲染后把这类文字还原为图片：只接受 Waline
     * 官方表情包地址（unpkg / npmmirror），其它内容不做任何改动。unpkg 地址顺便换成国内镜像。
     *
     * @return string JS 片段（在 Waline init 之后执行）
     */
    private static function walineEmojiFixScript(): string
    {
        return '';
    }

    /**
     * 同上（静态快照用）：把被转义的 Waline 表情代码还原成 <img>，只接受官方表情包地址。
     *
     * @param string $html Waline 接口返回的评论 HTML
     * @return string
     */
    private static function restoreWalineEmoji(string $html): string
    {
        return $html;
    }

    /**
     * 读取 Waline 公开评论接口（GET <server>/api/comment?path=...），生成静态评论快照 HTML。
     *
     * 仅静态页生成时调用；短超时（连接 2 秒 / 总计 4 秒），任何失败都返回空串，不影响页面生成。
     * Waline 返回的 comment 字段是服务端 Markdown 渲染结果（markdown-it，html:false），
     * 这里仍做一次白名单过滤再输出。昵称、链接、时间全部转义。
     *
     * @param string $server Waline 服务端地址（不带结尾斜杠）
     * @param string $path 文章路径（与前端 path 一致）
     * @return string
     */
    private static function fetchWalineSnapshot(string $server, string $path): string
    {
        return '';
    }

    /**
     * 单条 Waline 评论的快照 HTML
     *
     * @param array $c
     * @param bool $isReply
     * @param string $replies 已生成的子回复 <li> 列表
     * @return string
     */
    private static function walineSnapshotItem(array $c, bool $isReply, string $replies = ''): string
    {
        return '';
    }

    /**
     * 评论 HTML 白名单过滤：只保留常见排版标签，去掉所有属性（a 保留 http(s) href，img 保留 http(s) src/alt），
     * 丢弃 script/style/iframe 等标签及其内容。
     *
     * @param string $html
     * @return string
     */
    private static function sanitizeCommentHtml(string $html): string
    {
        return '';
    }

    /**
     * Twikoo 评论块
     *
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function buildTwikooBlock(array $row, string $permalink): string
    {
        return '';
    }

    /**
     * Artalk 评论块
     *
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function buildArtalkBlock(array $row, string $permalink): string
    {
        return '';
    }

    /**
     * Giscus 评论块
     *
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function buildGiscusBlock(array $row, string $permalink): string
    {
        return '';
    }

    /**
     * 自定义评论代码块（替换 {{cid}} {{url}} {{path}} {{title}} {{slug}} 占位符）
     *
     * @param array $row
     * @param string $permalink
     * @return string
     */
    private static function buildCustomBlock(array $row, string $permalink): string
    {
        return '';
    }

    /**
     * 生成 Garrul 评论挂载块（挂载 div + 加载脚本）
     *
     * @param array $row
     * @param string $permalink
     * @return string 未开启或数据不完整时返回空串
     */
    private static function buildGarrulBlock(array $row, string $permalink, bool $ssr = false): string
    {
        return '';
    }

    /**
     * 拉取 Garrul Worker 的静态评论片段（GET <api>/ssr/<slug>）。
     *
     * 仅静态页生成时调用。短超时（连接 2 秒 / 总计 4 秒），任何失败都返回空串，
     * 不影响文章静态页的生成。返回内容必须带 data-garrul-ssr 标记，避免把代理或
     * 错误页当成评论 HTML 嵌进页面。
     *
     * @param string $api Worker 地址（不带结尾斜杠）
     * @param string $slug 评论线程标识（post-<cid>）
     * @return string 可内联的 HTML 片段；失败时为空串
     */
    private static function fetchGarrulSsr(string $api, string $slug): string
    {
        return '';
    }

    /**
     * Garrul 懒加载脚本：评论区进入视口附近才加载 embed.js（与 Garrul 官方 lazy-load 示例一致）
     *
     * @param string $embedUrl
     * @return string
     */
    private static function garrulLazyScript(string $embedUrl): string
    {
        return '';
    }

    /** 内置识别的评论区容器（按顺序尝试） */
    private const BUILTIN_CONTAINERS = ['#comments', '.joe_comment', '.comments-area', '.post-comments'];

    /** 自定义评论容器最多几个 */
    private const CONTAINER_MAX = 5;

    /** 命中的容器超过整页的这个比例就视为误判（很可能把正文一起包进去了） */
    private const CONTAINER_MAX_RATIO = 0.6;

    /** @var bool 本次请求是否已记录过容器日志 */
    private static $containerLogged = false;

    /**
     * 解析“自定义评论容器”：#id / .class，英文逗号分隔，最多 5 个
     *
     * @param string $value
     * @return string[]|null 解析后的选择器列表；格式不对返回 null；留空返回 []
     */
    private static function parseCommentContainers(string $value): ?array
    {
        return [];
    }

    /**
     * 表单校验规则：自定义评论容器格式
     *
     * @param mixed $value
     * @return bool
     */
    public static function validCommentContainer($value): bool
    {
        return self::parseCommentContainers((string) $value) !== null;
    }

    /**
     * 用于比较前后两次设置是否相同
     *
     * @param string $value
     * @return string
     */
    private static function containerKey(string $value): string
    {
        $list = self::parseCommentContainers($value);
        return $list === null ? 'invalid:' . trim($value) : implode(',', $list);
    }

    /**
     * 当前设置里的自定义评论容器（格式不对时视为未填写）
     *
     * @return string[]
     */
    private static function commentContainers(): array
    {
        return [];
    }

    /**
     * 找到某个选择器对应节点的完整范围（开始标签到对应的结束标签）
     *
     * @param string $html
     * @param string $selector #id 或 .class
     * @return array{0:int,1:int,2:string}|null [开始位置, 结束位置, 开始标签]；没找到或没闭合返回 null
     */
    private static function findContainerNode(string $html, string $selector): ?array
    {
        return null;
    }

    /**
     * 在页面里找评论区容器：先自定义，再内置；带安全检查（包含 <h1 或超过整页 60% 的节点不替换）
     *
     * @param string $html
     * @param string[] $custom 自定义选择器
     * @param string[] $probes 文章正文里的几段文字（见 articleProbes），自定义容器包含其中任意一段就视为包含正文
     * @return array{start:?int,end:?int,selector:string,custom:bool,size:int,tag:string,rejected:array,custom_missed:bool}
     */
    private static function locateCommentContainer(string $html, array $custom, array $probes = []): array
    {
        return [];
    }

    /**
     * 从文章正文里取几段文字，用来判断某个容器是否把正文也包进去了
     *
     * @param string $text 文章原始内容（数据库 text 字段）
     * @return string[]
     */
    private static function articleProbes(string $text): array
    {
        return [];
    }

    /**
     * 生成静态页时记录评论容器的识别结果：自定义容器没找到 / 被安全检查拦下时写日志和状态，供后台提示
     *
     * @param array $hit locateCommentContainer() 的结果
     * @param string[] $custom
     * @return void
     */
    private static function noteContainerResult(array $hit, array $custom): void
    {
    }

    /**
     * “评论区管理”里的评论容器检测区块
     *
     * @return Layout
     */
    private static function commentContainerTool(): Layout
    {
        $box = new Layout('div', ['class' => 'jth-cc-wrap', 'data-jth-pane-target' => 'comments']);
        $box->html('');
        return $box;
    }

    /**
     * 评论容器检测接口：回环抓取最新一篇已发布文章，返回会被替换的容器
     *
     * @return void
     */
    private static function handleContainerRequest(): void
    {
    }

    /**
     * 把 HTML 中 id="comments" 的元素整体替换为 $block。
     * 找不到时：$fallbackAppend 为 true 且存在 </body> 则插到 </body> 前，否则原样返回。
     *
     * @param string $html
     * @param string $block
     * @param bool $fallbackAppend
     * @return string
     */
    private static function replaceCommentsBlock(string $html, string $block, bool $fallbackAppend = true, ?string $postText = null): string
    {
        return $html;
    }

    /**
     * 输出缓冲回调：动态渲染的单篇文章页把主题评论区替换为 Garrul 评论组件
     *
     * @param string $buffer
     * @param int $phase
     * @return string
     */
    public static function filterDynamicOutput($buffer, $phase = 0)
    {
        return $buffer;
    }

    /**
     * 进度条区块
     *
     * @return string
     */
    private static function progressHtml(): string
    {
        return '<div class="jtsr-prog" id="jtsr-prog" role="status" aria-live="polite">'
            . '<div class="jtsr-prog-top"><span id="jtsr-prog-title">' . _t('正在重建…') . '</span><span><span id="jtsr-prog-num">0 / 0</span> '
            . '<button type="button" class="jtsr-prog-cancel" id="jtsr-prog-cancel">' . _t('停止') . '</button></span></div>'
            . '<div class="jtsr-prog-bar"><div class="jtsr-prog-fill" id="jtsr-prog-fill"></div></div>'
            . '<div class="jtsr-prog-msg" id="jtsr-prog-msg">' . _t('请保持本页打开；关闭页面会暂停，下次打开本页会自动继续。') . '</div>'
            . '</div>';
    }

    /**
     * 进度条脚本：点重建按钮后改为分批 AJAX 执行；脚本不可用时按钮仍走原来的整页重建
     *
     * @return string
     */
    private static function progressScript(): string
    {
        $security = Security::alloc();
        $base = Common::url('options-plugin.php?config=' . self::pluginName(), (string) Helper::options()->adminUrl);
        $cfg = [
            'url' => $base,
            'token' => $security->getToken('typechohub-job'),
            'job' => self::jobPublic(self::readJob()),
            't' => [
                'all' => _t('正在重建全部…'),
                'stale' => _t('正在重建缺失或过期的…'),
                'done' => _t('重建完成'),
                'doneMsg' => _t('文章 / 页面成功 %s，失败 %s；列表页成功 %s，失败 %s。页面即将刷新。'),
                'fails' => _t('失败：'),
                'err' => _t('请求出错，5 秒后重试：'),
                'busy' => _t('另一个窗口正在执行重建，这里只显示进度。'),
                'confirmStop' => _t('确定停止重建吗？已重建的页面会保留。'),
                'stopped' => _t('已停止。'),
                'licTitle' => _t('无法开始重建'),
            ],
        ];
        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return '(function(){var C=' . $json . ';'
            . 'var box=document.getElementById("jtsr-prog");if(!box||!window.fetch||!window.JSON){return;}'
            . 'var fill=document.getElementById("jtsr-prog-fill"),num=document.getElementById("jtsr-prog-num"),title=document.getElementById("jtsr-prog-title"),msg=document.getElementById("jtsr-prog-msg"),stop=document.getElementById("jtsr-prog-cancel");'
            . 'var btns=document.querySelectorAll("[data-jtsr-job]"),running=false,stopped=false;'
            . 'function esc(s){return String(s).replace(/[&<>"\']/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;","\"":"&quot;","\'":"&#39;"}[c];});}'
            . 'function fmt(s,a){var i=0;return s.replace(/%s/g,function(){return a[i++];});}'
            . 'function lock(on){for(var i=0;i<btns.length;i++){btns[i].style.pointerEvents=on?"none":"";btns[i].style.opacity=on?".55":"";}}'
            . 'function call(op,action){var u=C.url+"&jtsr_job="+op+"&_="+encodeURIComponent(C.token)+(action?"&action="+action:"")+"&r="+Date.now();'
            . 'return fetch(u,{credentials:"same-origin",headers:{"Accept":"application/json"}}).then(function(r){return r.json().then(function(d){if(!r.ok){var er=new Error(d&&d.error?d.error:("HTTP "+r.status));er.stop=!!(d&&d.license);throw er;}return d;});});}'
            . 'function show(d){box.className="jtsr-prog is-on";if(d.action){title.textContent=d.action==="rebuild_stale"?C.t.stale:C.t.all;}'
            . 'num.textContent=(d.pos||0)+" / "+(d.total||0);fill.style.width=(d.percent||0)+"%";'
            . 'var m="";if(d.notice){m=esc(d.notice)+" ";}if(d.busy){m+=C.t.busy+" ";}if(d.errors&&d.errors.length){var e=[];for(var i=0;i<d.errors.length&&i<3;i++){e.push(esc(d.errors[i].what)+"："+esc(d.errors[i].reason));}m+="<b>"+C.t.fails+"</b>"+e.join("<br>");}if(m){msg.innerHTML=m;}}'
            . 'function finish(d){running=false;fill.style.width="100%";title.textContent=C.t.done;stop.style.display="none";'
            . 'msg.innerHTML=esc(fmt(C.t.doneMsg,[d.ok,d.fail,d.list_ok,d.list_fail]));setTimeout(function(){location.href=C.url;},2500);}'
            . 'function loop(op,action){if(stopped){return;}call(op,action).then(function(d){show(d);if(d.state==="done"){finish(d);return;}if(d.state==="none"){running=false;lock(false);return;}'
            . 'setTimeout(function(){loop(d.busy?"status":"step");},d.busy?2000:150);}).catch(function(e){if(e.stop){running=false;lock(false);stop.style.display="none";title.textContent=C.t.licTitle;msg.textContent=e.message;return;}msg.textContent=C.t.err+e.message;setTimeout(function(){loop("step");},5000);});}'
            . 'function start(action){if(running){return;}running=true;stopped=false;lock(true);stop.style.display="";box.className="jtsr-prog is-on";num.textContent="0 / …";fill.style.width="0";loop("start",action);}'
            . 'for(var i=0;i<btns.length;i++){(function(b){b.addEventListener("click",function(ev){ev.preventDefault();start(b.getAttribute("data-jtsr-job"));});})(btns[i]);}'
            . 'stop.addEventListener("click",function(){if(!confirm(C.t.confirmStop)){return;}stopped=true;call("cancel").then(function(){running=false;lock(false);msg.textContent=C.t.stopped;setTimeout(function(){location.href=C.url;},800);});});'
            . 'if(C.job&&C.job.state==="running"){running=true;lock(true);show(C.job);loop("step");}'
            . '})();';
    }
    // ---------------------------------------------------------------- 分批重建（进度条）与重建日志

    /**
     * 重建任务文件
     *
     * @return string
     */
    private static function jobFile(): string
    {
        return self::staticRoot() . '/.job.json';
    }

    /**
     * 重建日志文件
     *
     * @return string
     */
    private static function runLogFile(): string
    {
        return self::staticRoot() . '/.runlog.json';
    }

    /**
     * 读取当前重建任务（没有任务时返回 null）
     *
     * @return array|null
     */
    private static function readJob(): ?array
    {
        $f = self::jobFile();
        if (!is_file($f)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($f), true);
        return is_array($d) && isset($d['items']) && is_array($d['items']) ? $d : null;
    }

    /**
     * 保存重建任务
     *
     * @param array $job
     * @return void
     */
    private static function writeJob(array $job): void
    {
        if (!self::ensureDir(self::staticRoot())) {
            return;
        }
        $json = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            self::atomicWrite(self::jobFile(), $json);
        }
    }

    /**
     * 创建重建任务：把要处理的文章 / 页面 / 列表页排成清单
     *
     * @param string $action rebuild_all|rebuild_stale
     * @return array
     */
    private static function createJob(string $action): array
    {
        $items = [];
        $skipped = 0;
        $manifest = self::readManifest();

        // 关闭了独立页面静态化：先删除已生成的独立页面
        if (!self::pagesEnabled()) {
            foreach (array_keys($manifest['posts']) as $k) {
                $r = self::getPostRow((int) $k);
                if ($r !== null && ($r['type'] ?? '') === 'page') {
                    self::removeByCid((int) $k);
                }
            }
            $manifest = self::readManifest();
        }

        $cids = array_merge(self::publishedPostIds(), self::pagesEnabled() ? self::publishedPageIds() : []);
        foreach ($cids as $cid) {
            if ($action === 'rebuild_stale') {
                $row = self::getPostRow($cid);
                if ($row === null || !self::needsRebuild($row, $manifest)) {
                    $skipped++;
                    continue;
                }
            }
            $items[] = ['k' => 'c', 'id' => (int) $cid];
        }
        $listCount = 0;
        if (self::listsEnabled()) {
            foreach (self::listTargets() as $path => $info) {
                $items[] = ['k' => 'l', 'path' => (string) $path, 'type' => $info['type'], 'mid' => (int) $info['mid'], 'page' => (int) $info['page']];
                $listCount++;
            }
        } else {
            self::removeAllLists();
        }

        $job = [
            'id' => bin2hex(random_bytes(6)),
            'action' => $action,
            'started' => time(),
            'updated' => time(),
            'items' => $items,
            'pos' => 0,
            'total' => count($items),
            'content_total' => count($cids),
            'list_total' => $listCount,
            'ok' => 0,
            'fail' => 0,
            'list_ok' => 0,
            'list_fail' => 0,
            'skipped' => $skipped,
            'errors' => [],
            'done' => false,
        ];
        self::writeJob($job);
        return $job;
    }

    /**
     * 处理一批：在 $budget 秒内尽量多处理几项，返回最新任务状态
     *
     * @param array $job
     * @param float $budget
     * @return array
     */
    private static function stepJob(array $job, float $budget = 5.0): array
    {
        if (!empty($job['done'])) {
            return $job;
        }
        if (strlen(self::siteSeal()) !== 16) {
            $job['done'] = true;
            $job['finished'] = time();
            self::jobError($job, '-', 'stopped');
            self::writeJob($job);
            return $job;
        }
        $start = microtime(true);
        $total = count($job['items']);
        while ($job['pos'] < $total) {
            $item = $job['items'][$job['pos']];
            $job['pos']++;
            try {
                if ($item['k'] === 'c') {
                    $id = (int) $item['id'];
                    if (self::rebuildByCid($id)) {
                        $job['ok']++;
                    } else {
                        $job['fail']++;
                        $st = self::readStatus();
                        $info = $st['failures'][(string) $id] ?? [];
                        self::jobError($job, (string) ($info['title'] ?? ('#' . $id)), (string) ($info['reason'] ?? 'failed'));
                    }
                } else {
                    $r = self::buildListPath((string) $item['path'], $item);
                    if ($r === true) {
                        $job['list_ok']++;
                    } elseif ($r === false) {
                        $job['list_fail']++;
                        self::jobError($job, (string) $item['path'], 'list fetch failed');
                    }
                }
            } catch (\Throwable $e) {
                if ($item['k'] === 'c') {
                    $job['fail']++;
                } else {
                    $job['list_fail']++;
                }
                self::jobError($job, $item['k'] === 'c' ? '#' . (int) $item['id'] : (string) $item['path'], $e->getMessage());
            }
            if (microtime(true) - $start >= $budget) {
                break;
            }
        }
        $job['updated'] = time();
        if ($job['pos'] >= $total) {
            $job = self::finishJob($job);
        }
        self::writeJob($job);
        return $job;
    }

    /**
     * 记录一条失败（最多保留 50 条）
     *
     * @param array $job
     * @param string $what
     * @param string $reason
     * @return void
     */
    private static function jobError(array &$job, string $what, string $reason): void
    {
        if (count($job['errors']) < 50) {
            $job['errors'][] = ['what' => $what, 'reason' => $reason];
        }
    }

    /**
     * 任务结束：清理多余列表页、记录最近一次结果、写入重建日志
     *
     * @param array $job
     * @return array
     */
    private static function finishJob(array $job): array
    {
        $job['done'] = true;
        $job['finished'] = time();
        if (self::listsEnabled() && (int) $job['list_fail'] === 0) {
            // 只有列表页全部成功时才清理多余列表页，避免网络抖动误删
            $keep = [];
            foreach ($job['items'] as $it) {
                if ($it['k'] === 'l') {
                    $keep[$it['path']] = true;
                }
            }
            $stale = [];
            foreach (array_keys(self::readManifest()['lists']) as $p) {
                if (!isset($keep[$p])) {
                    $stale[] = (string) $p;
                }
            }
            if (!empty($stale)) {
                self::removeLists($stale);
            }
        }
        self::saveLastRun(
            (string) $job['action'],
            (int) $job['ok'],
            (int) $job['fail'],
            (int) $job['skipped'],
            (int) $job['content_total'],
            0,
            (int) $job['list_ok'],
            (int) $job['list_fail']
        );
        if ($job['action'] !== 'rebuild_stale') {
            $status = self::readStatus();
            $status['last_full'] = time();
            self::writeStatus($status);
        }
        self::appendRunLog([
            'time' => (int) $job['started'],
            'seconds' => max(0, time() - (int) $job['started']),
            'action' => (string) $job['action'],
            'ok' => (int) $job['ok'],
            'fail' => (int) $job['fail'],
            'skipped' => (int) $job['skipped'],
            'list_ok' => (int) $job['list_ok'],
            'list_fail' => (int) $job['list_fail'],
            'errors' => array_slice($job['errors'], 0, 20),
        ]);
        return $job;
    }

    /**
     * 追加一条重建日志（保留最近 20 条）
     *
     * @param array $entry
     * @return void
     */
    private static function appendRunLog(array $entry): void
    {
        if (!self::ensureDir(self::staticRoot())) {
            return;
        }
        $log = self::readRunLog();
        array_unshift($log, $entry);
        $log = array_slice($log, 0, 20);
        $json = json_encode($log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            self::atomicWrite(self::runLogFile(), $json);
        }
    }

    /**
     * 读取重建日志（新的在前）
     *
     * @return array
     */
    private static function readRunLog(): array
    {
        $f = self::runLogFile();
        if (!is_file($f)) {
            return [];
        }
        $d = json_decode((string) @file_get_contents($f), true);
        return is_array($d) ? array_values(array_filter($d, 'is_array')) : [];
    }

    /**
     * 任务的对外状态（不含清单）
     *
     * @param array|null $job
     * @return array
     */
    private static function jobPublic(?array $job): array
    {
        if ($job === null) {
            return ['state' => 'none'];
        }
        $done = (int) $job['pos'];
        $total = (int) $job['total'];
        return [
            'state' => !empty($job['done']) ? 'done' : 'running',
            'id' => (string) $job['id'],
            'action' => (string) $job['action'],
            'pos' => $done,
            'total' => $total,
            'percent' => $total > 0 ? (int) floor($done * 100 / $total) : 100,
            'ok' => (int) $job['ok'],
            'fail' => (int) $job['fail'],
            'list_ok' => (int) $job['list_ok'],
            'list_fail' => (int) $job['list_fail'],
            'skipped' => (int) $job['skipped'],
            'errors' => array_slice($job['errors'], 0, 10),
            'stalled' => empty($job['done']) && time() - (int) $job['updated'] > 120,
        ];
    }

    /**
     * 后台 AJAX：开始 / 继续 / 查询 / 取消重建任务（只接受管理员 + 安全 token）
     * 地址：options-plugin.php?config=<插件>&jtsr_job=start|step|status|cancel&action=...&_=<token>
     *
     * @return void
     */
    private static function handleJobRequest(): void
    {
        $op = isset($_GET['jtsr_job']) ? (string) $_GET['jtsr_job'] : '';
        if (!in_array($op, ['start', 'step', 'status', 'cancel'], true)) {
            return;
        }
        $security = Security::alloc();
        $token = isset($_GET['_']) ? (string) $_GET['_'] : '';
        $expect = $security->getToken('typechohub-job');
        if (!hash_equals($expect, $token)) {
            self::jsonOut(['error' => _t('安全校验失败，请刷新页面后重试')], 403);
        }

        @ignore_user_abort(true);
        @set_time_limit(120);

        $root = self::staticRoot();
        if (!self::ensureDir($root)) {
            self::jsonOut(['error' => _t('静态目录不可写：%s', $root)], 500);
        }
        $fh = @fopen($root . '/.job.lock', 'c');
        if ($fh === false) {
            self::jsonOut(['error' => _t('无法创建任务锁')], 500);
        }
        // 同一时间只允许一个浏览器窗口推进任务；拿不到锁就只返回状态
        $locked = @flock($fh, LOCK_EX | LOCK_NB);
        try {
            $job = self::readJob();
            if ($op === 'cancel' && $locked) {
                @unlink(self::jobFile());
                self::jsonOut(['state' => 'none', 'cancelled' => true]);
            }
            if ($op === 'start' && $locked) {
                if ($job !== null && empty($job['done']) && !self::jobPublic($job)['stalled']) {
                    self::jsonOut(self::jobPublic($job) + ['notice' => _t('已有重建任务在进行，继续显示它的进度')]);
                }
                [$licOk, $licMsg] = self::licenseCheckForRebuild();
                if (!$licOk) {
                    self::jsonOut(['error' => $licMsg, 'license' => true], 403);
                }
                $action = isset($_GET['action']) && $_GET['action'] === 'rebuild_stale' ? 'rebuild_stale' : 'rebuild_all';
                $job = self::createJob($action);
                if ($licMsg !== '') {
                    self::jsonOut(self::jobPublic($job) + ['busy' => false, 'notice' => $licMsg]);
                }
            }
            // start 只建清单立即返回（进度条马上显示总数），之后每次 step 处理一批
            if ($op === 'step' && $locked && $job !== null && empty($job['done'])) {
                self::$cfBulk = true;
                try {
                    $job = self::stepJob($job);
                } finally {
                    self::$cfBulk = false;
                }
                if (!empty($job['done'])) {
                    try {
                        self::cfPurgeSite();
                    } catch (\Throwable $e) {
                        self::log('cloudflare purge error: ' . $e->getMessage());
                    }
                }
            }
            self::jsonOut(self::jobPublic($job) + ['busy' => !$locked]);
        } finally {
            if ($locked) {
                @flock($fh, LOCK_UN);
            }
            @fclose($fh);
        }
    }

    /**
     * 输出 JSON 并结束请求
     *
     * @param array $data
     * @param int $code
     * @return void
     */
    private static function jsonOut(array $data, int $code = 200): void
    {
        // Typecho 的输出缓冲回调在清空缓冲时也会执行，并按它自己的 Response 状态发出状态行（默认 200），
        // 所以先同步 Response 状态，清空缓冲后再明确发一次状态行
        try {
            Response::getInstance()->setStatus($code);
        } catch (\Throwable $e) {
            // 忽略
        }
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            $proto = isset($_SERVER['SERVER_PROTOCOL']) && preg_match('#^HTTP/[\d.]+$#', (string) $_SERVER['SERVER_PROTOCOL']) ? (string) $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
            $texts = [200 => 'OK', 403 => 'Forbidden', 500 => 'Internal Server Error'];
            header($proto . ' ' . $code . ' ' . ($texts[$code] ?? ''), true, $code);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * 后台“重建日志”区块
     *
     * @return string
     */
    private static function runLogHtml(): string
    {
        $log = self::readRunLog();
        $esc = function (string $s): string {
            return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        };
        $labels = [
            'rebuild_all' => _t('重建全部'),
            'rebuild_stale' => _t('仅重建缺失或过期'),
            'auto_daily' => _t('每日自动整站重建'),
        ];
        if (empty($log)) {
            return '<div class="jtsr-log-empty">' . _t('还没有重建记录。') . '</div>';
        }
        $h = '<table class="jtsr-log"><thead><tr><th>' . _t('时间') . '</th><th>' . _t('操作') . '</th><th>' . _t('文章 / 页面') . '</th><th>' . _t('列表页') . '</th><th>' . _t('用时') . '</th></tr></thead><tbody>';
        foreach (array_slice($log, 0, 10) as $e) {
            $when = (new \Typecho\Date((int) ($e['time'] ?? 0)))->format('m-d H:i');
            $bad = (int) ($e['fail'] ?? 0) + (int) ($e['list_fail'] ?? 0) > 0;
            $h .= '<tr class="' . ($bad ? 'is-bad' : '') . '"><td>' . $esc($when) . '</td>'
                . '<td>' . $esc($labels[$e['action'] ?? ''] ?? (string) ($e['action'] ?? '')) . '</td>'
                . '<td>' . _t('成功 %d', (int) ($e['ok'] ?? 0)) . ((int) ($e['fail'] ?? 0) > 0 ? ' / <b>' . _t('失败 %d', (int) $e['fail']) . '</b>' : '')
                . ((int) ($e['skipped'] ?? 0) > 0 ? ' / ' . _t('跳过 %d', (int) $e['skipped']) : '') . '</td>'
                . '<td>' . _t('成功 %d', (int) ($e['list_ok'] ?? 0)) . ((int) ($e['list_fail'] ?? 0) > 0 ? ' / <b>' . _t('失败 %d', (int) $e['list_fail']) . '</b>' : '') . '</td>'
                . '<td>' . _t('%d 秒', (int) ($e['seconds'] ?? 0)) . '</td></tr>';
            if (!empty($e['errors']) && is_array($e['errors'])) {
                $items = [];
                foreach (array_slice($e['errors'], 0, 5) as $er) {
                    $items[] = $esc((string) ($er['what'] ?? '')) . '：' . $esc((string) ($er['reason'] ?? ''));
                }
                $h .= '<tr class="jtsr-log-err"><td colspan="5">' . implode('<br>', $items) . '</td></tr>';
            }
        }
        return $h . '</tbody></table>';
    }

    // ---------------------------------------------------------------- 关联页面（相邻文章 / 分类标签变动 / 每日整站重建）

    /**
     * 与某个发布时间相邻的上一篇、下一篇已发布文章 cid
     *
     * @param int $created
     * @param int $exclude 排除的 cid（文章自身）
     * @return int[]
     */
    private static function neighborIds(int $created, int $exclude = 0): array
    {
        $db = Db::get();
        $ids = [];
        try {
            $prev = $db->fetchRow(
                $db->select('cid')->from('table.contents')
                    ->where('type = ?', 'post')->where('status = ?', 'publish')
                    ->where('created < ?', $created)->where('cid <> ?', $exclude)
                    ->order('created', Db::SORT_DESC)->limit(1)
            );
            $next = $db->fetchRow(
                $db->select('cid')->from('table.contents')
                    ->where('type = ?', 'post')->where('status = ?', 'publish')
                    ->where('created > ?', $created)->where('created <= ?', time())->where('cid <> ?', $exclude)
                    ->order('created', Db::SORT_ASC)->limit(1)
            );
        } catch (\Throwable $e) {
            return [];
        }
        foreach ([$prev, $next] as $r) {
            if (is_array($r) && (int) ($r['cid'] ?? 0) > 0) {
                $ids[] = (int) $r['cid'];
            }
        }
        return $ids;
    }

    /**
     * 记下文章变动前的状态（所在分类 / 标签、发布时间），供请求结束后重建关联页面
     *
     * @param int $cid
     * @return void
     */
    private static function rememberRelated(int $cid): void
    {
        if (isset(self::$listMids[$cid])) {
            return;
        }
        try {
            $row = self::getPostRow($cid);
            if ($row !== null && ($row['type'] ?? '') === 'post') {
                self::$listMids[$cid] = self::postListMids($cid);
                self::$createdAt[$cid] = (int) ($row['created'] ?? 0);
            }
        } catch (\Throwable $e) {
            // 忽略：最多少重建几个关联页面
        }
    }

    /**
     * 每天自动整站重建是否开启
     *
     * @return bool
     */
    private static function dailyRebuildEnabled(): bool
    {
        return false;
    }

    /**
     * 每天自动整站重建：到时间了就在当前请求结束后（先把页面返回给访客）执行一次
     * 只由动态请求（后台、搜索等）触发；静态页由 Nginx 直接输出，不会触发。
     *
     * @return void
     */
    private static function maybeScheduleDaily(): void
    {
    }

    /**
     * 执行每日整站重建（shutdown 中运行）
     *
     * @return void
     */
    public static function runDailyRebuild(): void
    {
    }

    /**
     * 先把响应发给浏览器（PHP-FPM），再继续在后台执行
     *
     * @return void
     */
    private static function finishClientResponse(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            $guard = 0;
            while (ob_get_level() > 0 && $guard++ < 20) {
                if (!@ob_end_flush()) {
                    break;
                }
            }
            @fastcgi_finish_request();
        }
        @ignore_user_abort(true);
        @set_time_limit(0);
    }

    /**
     * 后台改分类 / 标签（/action/metas-category-edit、/action/metas-tag-edit）：
     * Typecho 没有提供分类标签的插件钩子，这里在请求开始时记下相关分类 / 标签与文章，
     * 请求结束后对比，有变化就重建相关文章与列表页。
     *
     * @return void
     */
    private static function watchMetasAction(): void
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $path = (string) parse_url($uri, PHP_URL_PATH);
        if (!preg_match('#/action/metas-(category|tag)-edit/?$#', $path, $m)) {
            return;
        }
        $type = $m[1];
        $mids = [];
        foreach (['mid', 'merge'] as $k) {
            $v = $_POST[$k] ?? ($_GET[$k] ?? null);
            foreach ((array) $v as $x) {
                if (is_scalar($x) && (int) $x > 0) {
                    $mids[] = (int) $x;
                }
            }
        }
        $mids = array_values(array_unique($mids));
        if (empty($mids)) {
            return;
        }
        try {
            self::$metasWatch = [
                'type' => $type,
                'mids' => $mids,
                'before' => self::metasSnapshot($mids),
                'cids' => self::metasPostIds($mids),
            ];
        } catch (\Throwable $e) {
            return;
        }
        register_shutdown_function([__CLASS__, 'runMetasRebuild']);
    }

    /**
     * 分类 / 标签当前的名称、缩略名、父级
     *
     * @param int[] $mids
     * @return array<int, string>
     */
    private static function metasSnapshot(array $mids): array
    {
        $db = Db::get();
        $out = [];
        $rows = $db->fetchAll($db->select('mid', 'name', 'slug', 'parent', 'type')->from('table.metas')->where('mid IN ?', $mids));
        foreach ($rows as $r) {
            $out[(int) $r['mid']] = $r['type'] . '|' . $r['name'] . '|' . $r['slug'] . '|' . (int) $r['parent'];
        }
        return $out;
    }

    /**
     * 属于这些分类 / 标签的文章 cid
     *
     * @param int[] $mids
     * @return int[]
     */
    private static function metasPostIds(array $mids): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select('cid')->from('table.relationships')->where('mid IN ?', $mids));
        $ids = [];
        foreach ($rows as $r) {
            $ids[(int) $r['cid']] = true;
        }
        return array_keys($ids);
    }

    /**
     * 分类 / 标签改动后的重建（shutdown 中运行）
     *
     * @return void
     */
    public static function runMetasRebuild(): void
    {
        $w = self::$metasWatch;
        self::$metasWatch = null;
        if (!is_array($w)) {
            return;
        }
        try {
            $after = self::metasSnapshot($w['mids']);
            $afterCids = self::metasPostIds($w['mids']);
            $metaChanged = $after !== $w['before'];
            sort($afterCids);
            $beforeCids = $w['cids'];
            sort($beforeCids);
            if (!$metaChanged && $afterCids === $beforeCids) {
                return;
            }
            self::finishClientResponse();

            // 1) 相关文章：面包屑、分类名，以及永久链接里带分类时的网址都可能变了
            $cids = array_values(array_unique(array_merge($w['cids'], $afterCids)));
            if (!self::licenseActive() || !self::renderTrusted()) {
                // 未激活 / 已到期：相关文章和列表页改为动态输出
                foreach ($cids as $cid) {
                    self::removeByCid((int) $cid);
                }
                $scope = [];
                foreach ($w['mids'] as $mid) {
                    $scope[] = $w['type'] . ':' . (int) $mid;
                }
                $cats = [];
                $tags = [];
                foreach ($cids as $cid) {
                    $mids = self::postListMids((int) $cid);
                    $cats = array_merge($cats, $mids['category']);
                    $tags = array_merge($tags, $mids['tag']);
                }
                self::removeListsUnlicensed($cats, $tags, $scope);
                return;
            }
            foreach ($cids as $cid) {
                $row = self::getPostRow((int) $cid);
                if ($row !== null && ($row['type'] ?? '') === 'post') {
                    self::rebuildByCid((int) $cid);
                }
            }

            // 2) 列表页：首页 + 涉及的分类 / 标签（已删除的分类标签会在这里清掉其静态页）
            if (self::listsEnabled()) {
                $cats = [];
                $tags = [];
                foreach ($cids as $cid) {
                    $mids = self::postListMids((int) $cid);
                    $cats = array_merge($cats, $mids['category']);
                    $tags = array_merge($tags, $mids['tag']);
                }
                $scope = ['index:0'];
                foreach ($w['mids'] as $mid) {
                    $scope[] = $w['type'] . ':' . (int) $mid;
                    if ($w['type'] === 'category') {
                        $cats[] = (int) $mid;
                    } else {
                        $tags[] = (int) $mid;
                    }
                }
                foreach (array_unique($cats) as $m) {
                    $scope[] = 'category:' . (int) $m;
                }
                foreach (array_unique($tags) as $m) {
                    $scope[] = 'tag:' . (int) $m;
                }
                self::rebuildLists(self::listTargetsFor($cats, $tags), false, $scope);
            }
            self::log('metas changed (' . $w['type'] . ' ' . implode(',', $w['mids']) . '): rebuilt ' . count($cids) . ' posts');
        } catch (\Throwable $e) {
            self::log('metas rebuild error: ' . $e->getMessage());
        }
    }

    /**
     * 整站重建：文章、独立页面、列表页（后台按钮与每日自动重建共用）
     *
     * @param string $action rebuild_all|rebuild_stale|auto_daily
     * @return array{ok:int,fail:int,skipped:int,total:int,list_ok:int,list_fail:int}
     */
    private static function rebuildEverything(string $action): array
    {
        $started = time();
        self::$cfBulk = true;
        try {
            return self::doRebuildEverything($action, $started);
        } finally {
            self::$cfBulk = false;
            try {
                self::cfPurgeSite();
            } catch (\Throwable $e) {
                self::log('cloudflare purge error: ' . $e->getMessage());
            }
        }
    }

    /**
     * rebuildEverything 的实际执行部分
     *
     * @param string $action
     * @param int $started
     * @return array
     */
    private static function doRebuildEverything(string $action, int $started): array
    {
        $ok = 0;
        $fail = 0;
        $cids = array_merge(self::publishedPostIds(), self::pagesEnabled() ? self::publishedPageIds() : []);
        $manifest = self::readManifest();
        // 关闭了独立页面静态化：删除已生成的独立页面
        if (!self::pagesEnabled()) {
            foreach (array_keys($manifest['posts']) as $k) {
                $r = self::getPostRow((int) $k);
                if ($r !== null && ($r['type'] ?? '') === 'page') {
                    self::removeByCid((int) $k);
                }
            }
            $manifest = self::readManifest();
        }
        $skipped = 0;
        foreach ($cids as $cid) {
            if ($action === 'rebuild_stale') {
                $row = self::getPostRow($cid);
                if ($row === null || !self::needsRebuild($row, $manifest)) {
                    $skipped++;
                    continue;
                }
            }
            if (self::rebuildByCid($cid)) {
                $ok++;
            } else {
                $fail++;
            }
            $manifest = self::readManifest();
        }
        // 列表页（首页 / 分类 / 标签）：每次都全部重新生成（文章变动会影响列表内容）
        $listOk = 0;
        $listFail = 0;
        if (self::listsEnabled()) {
            [$listOk, $listFail] = self::rebuildLists(self::listTargets(), true);
        } else {
            self::removeAllLists();
        }
        self::saveLastRun($action, $ok, $fail, $skipped, count($cids), 0, $listOk, $listFail);
        if ($action !== 'rebuild_stale') {
            $status = self::readStatus();
            $status['last_full'] = time();
            self::writeStatus($status);
        }
        self::appendRunLog([
            'time' => $started,
            'seconds' => max(0, time() - $started),
            'action' => $action,
            'ok' => $ok,
            'fail' => $fail,
            'skipped' => $skipped,
            'list_ok' => $listOk,
            'list_fail' => $listFail,
            'errors' => [],
        ]);
        return ['ok' => $ok, 'fail' => $fail, 'skipped' => $skipped, 'total' => count($cids), 'list_ok' => $listOk, 'list_fail' => $listFail];
    }

    // ---------------------------------------------------------------- 列表页 / 独立页面静态化

    /**
     * 列表页静态化开关
     *
     * @return bool
     */
    private static function listsEnabled(): bool
    {
        return false;
    }

    /**
     * 独立页面静态化开关
     *
     * @return bool
     */
    private static function pagesEnabled(): bool
    {
        return false;
    }

    /**
     * 列表页最多生成多少页（每个首页 / 分类 / 标签）
     *
     * @return int
     */
    private static function listPageLimit(): int
    {
        $n = (int) self::settings()->static_list_pages;
        return $n < 1 ? 1 : min($n, 500);
    }

    /**
     * 文章 / 页面是否勾选了“不生成静态页”（自定义字段 jth_nostatic = 1）
     *
     * @param int $cid
     * @return bool
     */
    private static function optedOut(int $cid): bool
    {
        return false;
    }

    /**
     * 编辑器“自定义字段”里加一个“不生成静态页”的选项（文章和独立页面都有）
     *
     * @param Layout $layout
     * @return void
     */
    public static function onDefaultFieldItems($layout = null)
    {
    }

    /**
     * 删除文章之前（分类 / 标签关系还在）：记下它所在的列表，删除后重建这些列表页
     *
     * @param mixed $cid
     * @param mixed $edit
     * @return void
     */
    public static function onBeforeDelete($cid = null, $edit = null)
    {
        $cid = (int) $cid;
        if ($cid > 0) {
            self::rememberRelated($cid);
        }
    }

    /**
     * 独立页面发布 / 更新后
     *
     * @param mixed $contents
     * @param mixed $edit
     * @return void
     */
    public static function onPageFinishPublish($contents = null, $edit = null)
    {
    }

    /**
     * 独立页面批量改状态后（Typecho 传入的 $page 为 cid）
     *
     * @param mixed $status
     * @param mixed $cid
     * @param mixed $edit
     * @return void
     */
    public static function onPageFinishMark($status = null, $cid = null, $edit = null)
    {
    }

    /**
     * 删除独立页面后
     *
     * @param mixed $cid
     * @param mixed $edit
     * @return void
     */
    public static function onPageFinishDelete($cid = null, $edit = null)
    {
    }

    /**
     * 当前请求是否是列表页类型（首页 / 分类 / 标签）
     *
     * @param mixed $archive
     * @return bool
     */
    private static function isListArchive($archive): bool
    {
        if (!is_object($archive) || !method_exists($archive, 'is')) {
            return false;
        }
        return $archive->is('index') || $archive->is('category') || $archive->is('tag');
    }

    /**
     * 首页 / 分类 / 标签的基础 URL 路径与分页 URL 格式
     *
     * @param string $type index|category|tag
     * @param array $meta 分类 / 标签行（index 时为空）
     * @return array{0:string,1:string}|null [第 1 页 URL, 第 N 页 URL（含 {page} 占位）]
     */
    private static function listRoutes(string $type, array $meta = []): ?array
    {
        return null;
    }

    /**
     * 首页设置为“显示某个独立页面 / 主题文件”时，首页不当作文章列表处理
     *
     * @return bool
     */
    private static function homeIsRecentList(): bool
    {
        $front = (string) (Helper::options()->frontPage ?? 'recent');
        return $front === '' || $front === 'recent';
    }

    /**
     * 列表包含的文章数（公开、无密码、已到发布时间）
     *
     * @param string $type index|category|tag
     * @param int $mid
     * @return int
     */
    private static function listPostCount(string $type, int $mid = 0): int
    {
        return 0;
    }

    /**
     * 某个分类的全部子孙分类 mid
     *
     * @param int $mid
     * @return int[]
     */
    private static function categoryChildren(int $mid): array
    {
        return [];
    }

    /**
     * 枚举要生成的列表页 URL 路径（首页 / 分类 / 标签，含分页，受“最多页数”限制）
     *
     * @param string|null $only 只枚举某一类：index|category|tag；null 为全部
     * @param int[] $mids 只枚举这些分类 / 标签（空为全部）
     * @return array<string, array{type:string,mid:int,page:int}> 以 URL 路径为键
     */
    private static function listTargets(?string $only = null, array $mids = []): array
    {
        return [];
    }

    /**
     * 文章所在的列表：分类（含全部上级分类）与标签的 mid
     *
     * @param int $cid
     * @return array{category:int[],tag:int[]}
     */
    private static function postListMids(int $cid): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select('mid', 'parent')->from('table.metas')->where('type = ?', 'category'));
        $parent = [];
        foreach ($rows as $r) {
            $parent[(int) $r['mid']] = (int) $r['parent'];
        }
        $cats = [];
        foreach (self::postCategories($cid) as $c) {
            $mid = (int) $c['mid'];
            $cats[] = $mid;
            $guard = 0;
            while (!empty($parent[$mid]) && $guard++ < 50) {
                $mid = $parent[$mid];
                $cats[] = $mid;
            }
        }
        $tags = [];
        $rows = $db->fetchAll(
            $db->select('table.metas.mid')->from('table.metas')
                ->join('table.relationships', 'table.relationships.mid = table.metas.mid')
                ->where('table.relationships.cid = ?', $cid)
                ->where('table.metas.type = ?', 'tag')
        );
        foreach ($rows as $r) {
            $tags[] = (int) $r['mid'];
        }
        return ['category' => array_values(array_unique($cats)), 'tag' => array_values(array_unique($tags))];
    }

    /**
     * 文章变动后需要重建的列表页：首页 + 指定分类 + 指定标签
     *
     * @param int[] $cats
     * @param int[] $tags
     * @return array<string, array{type:string,mid:int,page:int}>
     */
    private static function listTargetsFor(array $cats, array $tags): array
    {
        return [];
    }

    /**
     * 生成一个列表页静态文件（URL 路径 → 抓取 → 写入 → 记入 manifest['lists']）
     *
     * @param string $urlPath
     * @param array $info ['type','mid','page']
     * @return bool|null null 表示该分页实际不存在（主题自己改了每页篇数等），已跳过并删除旧文件
     */
    private static function buildListPath(string $urlPath, array $info): ?bool
    {
        return null;
    }

    /**
     * 回环抓取一个页面并校验 nonce（只接受经过 PHP 动态渲染、HTTP 200 的结果）
     *
     * @param string $urlPath
     * @param string|null $error
     * @param int|null $httpCode 回环请求的 HTTP 状态码
     * @return string|null 去掉 nonce 后的 HTML
     */
    private static function fetchRendered(string $urlPath, ?string &$error = null, ?int &$httpCode = null): ?string
    {
        return null;
    }

    /**
     * 重建一组列表页，并删除 manifest 里同类但已不再需要的列表页（例如文章变少后多出来的分页）
     *
     * @param array<string, array{type:string,mid:int,page:int}> $targets
     * @param bool $pruneAll 为 true 时删除 manifest 中所有不在 $targets 里的列表页（全量重建用）
     * @param string[] $scope 额外视为“本次涉及”的列表（type:mid），其中已没有文章的列表页会被删除
     * @return array{0:int,1:int} [成功, 失败]
     */
    private static function rebuildLists(array $targets, bool $pruneAll = false, array $scope = []): array
    {
        return [0, 0];
    }

    /**
     * 删除列表页静态文件并移出 manifest
     *
     * @param string[] $paths URL 路径
     * @return int 删除个数
     */
    private static function removeLists(array $paths): int
    {
        $lock = self::acquireLock();
        if ($lock === null) {
            return 0;
        }
        $n = 0;
        try {
            $manifest = self::readManifest();
            foreach ($paths as $path) {
                if (!isset($manifest['lists'][$path])) {
                    continue;
                }
                $rel = (string) ($manifest['lists'][$path]['rel'] ?? '');
                unset($manifest['lists'][$path]);
                self::cfQueue((string) $path);
                if ($rel !== '') {
                    self::deleteRel($rel);
                    $n++;
                }
            }
            self::writeManifest($manifest);
        } finally {
            self::releaseLock($lock);
        }
        return $n;
    }

    /**
     * 清掉全部列表页静态文件（关闭“列表页静态化”时用）
     *
     * @return int
     */
    private static function removeAllLists(): int
    {
        return self::removeLists(array_keys(self::readManifest()['lists']));
    }

    /**
     * 全部可静态化的独立页面 cid
     *
     * @return int[]
     */
    private static function publishedPageIds(): array
    {
        return [];
    }

    // ---------------------------------------------------------------- 数据与路径

    /**
     * 读取文章行
     *
     * @param int $cid
     * @return array|null
     */
    private static function getPostRow(int $cid): ?array
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select()->from('table.contents')->where('cid = ?', $cid)->limit(1));
        return is_array($row) ? $row : null;
    }

    /**
     * 是否允许静态化：仅公开且无密码的文章
     *
     * @param array $row
     * @return bool
     */
    private static function isEligible(array $row): bool
    {
        $type = (string) ($row['type'] ?? '');
        if ($type === 'page') {
            if (!self::pagesEnabled()) {
                return false;
            }
        } elseif ($type !== 'post') {
            return false;
        }
        return ($row['status'] ?? '') === 'publish'
            && trim((string) ($row['password'] ?? '')) === ''
            && (int) ($row['created'] ?? 0) <= time()
            && !self::optedOut((int) ($row['cid'] ?? 0));
    }

    /**
     * 全部可静态化的文章 cid
     *
     * @return int[]
     */
    private static function publishedPostIds(): array
    {
        $db = Db::get();
        $rows = $db->fetchAll(
            $db->select('cid', 'password')->from('table.contents')
                ->where('type = ?', 'post')
                ->where('status = ?', 'publish')
                ->order('cid', Db::SORT_ASC)
        );
        $ids = [];
        foreach ($rows as $row) {
            if (trim((string) ($row['password'] ?? '')) === '') {
                $ids[] = (int) $row['cid'];
            }
        }
        return $ids;
    }

    /**
     * 计算文章的永久链接（与 Widget\Base\Contents::filter 的 pathinfo 生成规则一致）
     *
     * @param array $row
     * @return string|null
     */
    public static function permalink(array $row): ?string
    {
        $options = Helper::options();
        $cid = (int) $row['cid'];

        $categories = self::postCategories($cid);

        $category = '';
        $directory = [];
        if (!empty($categories)) {
            $category = (string) $categories[0]['slug'];
            $directory = self::categoryParents((int) $categories[0]['mid']);
            $directory[] = $category;
        }

        $value = $row;
        $value['slug'] = urlencode((string) ($row['slug'] ?? ''));
        $value['category'] = urlencode($category);
        $value['directory'] = implode('/', array_map('urlencode', $directory));

        $date = new \Typecho\Date((int) $row['created']);
        $value['date'] = $date;
        $value['year'] = $date->year;
        $value['month'] = $date->month;
        $value['day'] = $date->day;

        try {
            $pathinfo = Router::url(($row['type'] ?? '') === 'page' ? 'page' : 'post', $value);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_string($pathinfo) || $pathinfo === '' || $pathinfo === '#') {
            return null;
        }
        return Common::url($pathinfo, $options->index);
    }

    /**
     * 某个分类的所有父级分类 slug（从顶层到直接父级）
     *
     * @param int $mid
     * @return array
     */
    private static function categoryParents(int $mid): array
    {
        $db = Db::get();
        $rows = $db->fetchAll($db->select('mid', 'parent', 'slug')->from('table.metas')->where('type = ?', 'category'));
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['mid']] = $r;
        }
        $parents = [];
        $current = $mid;
        $guard = 0;
        while (isset($map[$current]) && (int) $map[$current]['parent'] > 0 && isset($map[(int) $map[$current]['parent']]) && $guard++ < 50) {
            $current = (int) $map[$current]['parent'];
            array_unshift($parents, $map[$current]['slug']);
        }
        return $parents;
    }

    /**
     * 把 URL 路径映射为相对静态根目录的文件路径（例如 /blog/archives/123/ => blog/archives/123/index.html）
     * 同时校验：路径必须在站点 URL 前缀内、不允许 ".." 等。
     *
     * @param string $urlPath 已编码或解码的 URL 路径
     * @return string|null
     */
    public static function staticRel(string $urlPath): ?string
    {
        $decoded = rawurldecode($urlPath);
        if ($decoded === '' || strpos($decoded, "\0") !== false) {
            return null;
        }
        $decoded = str_replace('\\', '/', $decoded);
        $decoded = preg_replace('#/+#', '/', $decoded);
        $trimmed = trim((string) $decoded, '/');
        if ($trimmed === '') {
            // 站点装在域名根目录时的首页：<静态目录>/index.html
            $sitePrefix = trim((string) parse_url((string) Helper::options()->siteUrl, PHP_URL_PATH), '/');
            return ($sitePrefix === '' && $decoded[0] === '/') ? 'index.html' : null;
        }
        $segments = explode('/', $trimmed);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return null;
            }
        }

        $prefix = trim((string) parse_url((string) Helper::options()->siteUrl, PHP_URL_PATH), '/');
        if ($prefix !== '') {
            $prefixSegments = explode('/', $prefix);
            $head = array_slice($segments, 0, count($prefixSegments));
            if ($head !== $prefixSegments) {
                return null;
            }
        }

        return $trimmed . '/index.html';
    }

    /**
     * 默认静态根目录：Nginx 站点根目录下的 _static
     *
     * @return string
     */
    public static function defaultStaticRoot(): string
    {
        $root = rtrim(str_replace('\\', '/', __TYPECHO_ROOT_DIR__), '/');
        $prefix = trim((string) parse_url((string) Helper::options()->siteUrl, PHP_URL_PATH), '/');
        if ($prefix !== '') {
            $pos = strlen($root) - strlen($prefix);
            if ($pos > 0 && $root[$pos - 1] === '/' && substr($root, $pos) === $prefix) {
                $base = rtrim(substr($root, 0, $pos), '/');
                if ($base !== '') {
                    return $base . '/' . self::STATIC_DIR;
                }
            }
        }
        return $root . '/' . self::STATIC_DIR;
    }

    /**
     * 当前配置的静态根目录
     *
     * @return string
     */
    public static function staticRoot(): string
    {
        $cfg = self::settings();
        $root = rtrim(str_replace('\\', '/', trim((string) $cfg->static_root)), '/');
        if ($root === '') {
            $root = self::defaultStaticRoot();
        }
        return $root;
    }

    /**
     * 读取插件配置（带默认值；未配置时不抛异常）
     *
     * @return \Typecho\Config
     */
    private static function settings(): \Typecho\Config
    {
        $defaults = self::settingDefaults();
        try {
            $saved = Helper::options()->plugin(self::pluginName());
            foreach ($defaults as $k => $v) {
                $val = $saved->$k ?? null;
                if ($val !== null && $val !== '') {
                    $defaults[$k] = $val;
                }
            }
        } catch (\Throwable $e) {
            // 还没有保存过配置时使用默认值
        }
        return new \Typecho\Config($defaults);
    }

    /**
     * 全部设置项的默认值
     *
     * @return array<string,string>
     */
    private static function settingDefaults(): array
    {
        return [
            'static_root' => '',
            'fetch_base' => '',
            'verify_ssl' => '1',
            'static_lists' => '1',
            'static_list_pages' => '20',
            'static_pages' => '1',
            'rebuild_neighbors' => '1',
            'daily_rebuild' => '0',
            'rebuild_on_comment' => '0',
            'comment_system' => '0',
            'garrul_api' => '',
            'garrul_lazy' => '1',
            'garrul_ssr' => '1',
            'waline_server' => '',
            'waline_ssr' => '1',
            'waline_cdn' => '',
            'twikoo_env' => '',
            'artalk_server' => '',
            'artalk_site' => '',
            'giscus_repo' => '',
            'giscus_repo_id' => '',
            'giscus_category' => '',
            'giscus_category_id' => '',
            'giscus_mapping' => 'pathname',
            'comment_lazy' => '1',
            'comment_custom_code' => '',
            'comment_container' => '',
            'structured_data' => '1',
            'schema_home_name' => '',
            'schema_home_url' => '',
            'schema_blog_name' => '',
            'schema_blog_url' => '',
            'schema_org_name' => '',
            'schema_org_url' => '',
            'schema_org_logo' => '',
            'faq_schema' => '1',
            'schema_identity' => 'auto',
            'schema_org_type' => 'Organization',
            'schema_site_name' => '',
            'schema_site_alt' => '',
            'schema_site_desc' => '',
            'schema_same_as' => '',
            'schema_custom_jsonld' => '',
            'cf_purge' => '0',
            'cf_zone_id' => '',
            'cf_api_token' => '',
            'update_check' => '1',
            'notice_enable' => '1',
            'uninstall_purge' => '0',
        ];
    }

    /**
     * 评论重建开关是否开启
     *
     * @return bool
     */
    private static function commentRebuildEnabled(): bool
    {
        $cfg = self::settings();
        return (string) $cfg->rebuild_on_comment === '1';
    }

    // ---------------------------------------------------------------- 文件操作

    /**
     * 原子写入：先写临时文件再 rename
     *
     * @param string $target
     * @param string $content
     * @return bool
     */
    private static function atomicWrite(string $target, string $content): bool
    {
        $dir = dirname($target);
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $target)) {
            // Windows 下 rename 覆盖已存在文件可能失败，先删再改名
            @unlink($target);
            if (!@rename($tmp, $target)) {
                @unlink($tmp);
                return false;
            }
        }
        @chmod($target, 0644);
        return true;
    }

    /**
     * 删除相对静态根目录的文件，并向上清理空目录
     *
     * @param string $rel
     * @return void
     */
    private static function deleteRel(string $rel): void
    {
        $root = rtrim(str_replace('\\', '/', self::staticRoot()), '/');
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || strpos($rel, '..') !== false) {
            return;
        }
        $file = $root . '/' . $rel;
        if (is_file($file)) {
            @unlink($file);
        }
        $dir = str_replace('\\', '/', dirname($file));
        while ($dir !== $root && strpos($dir, $root . '/') === 0) {
            $items = @scandir($dir);
            if ($items === false || count($items) > 2) {
                break;
            }
            @rmdir($dir);
            $dir = str_replace('\\', '/', dirname($dir));
        }
    }

    /**
     * 确保目录存在
     *
     * @param string $dir
     * @return bool
     */
    private static function ensureDir(string $dir): bool
    {
        if (is_dir($dir)) {
            return true;
        }
        return @mkdir($dir, 0755, true) || is_dir($dir);
    }

    /**
     * 读取 manifest
     *
     * @return array
     */
    private static function readManifest(): array
    {
        $file = self::staticRoot() . '/' . self::MANIFEST_FILE;
        if (!is_file($file)) {
            return ['version' => 1, 'posts' => [], 'lists' => []];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['posts']) || !is_array($data['posts'])) {
            return ['version' => 1, 'posts' => [], 'lists' => []];
        }
        if (!isset($data['lists']) || !is_array($data['lists'])) {
            $data['lists'] = [];
        }
        return $data;
    }

    /**
     * 写入 manifest（调用方需持有锁）
     *
     * @param array $manifest
     * @return void
     */
    private static function writeManifest(array $manifest): void
    {
        $manifest['version'] = 1;
        $manifest['updated_at'] = time();
        if (!isset($manifest['posts']) || !is_array($manifest['posts'])) {
            $manifest['posts'] = [];
        }
        if (!isset($manifest['lists']) || !is_array($manifest['lists'])) {
            $manifest['lists'] = [];
        }
        $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            self::atomicWrite(self::staticRoot() . '/' . self::MANIFEST_FILE, $json);
        }
    }

    /**
     * 获取排他锁
     *
     * @return resource|null
     */
    private static function acquireLock()
    {
        $root = self::staticRoot();
        if (!self::ensureDir($root)) {
            return null;
        }
        $fh = @fopen($root . '/' . self::LOCK_FILE, 'c');
        if ($fh === false) {
            return null;
        }
        if (!@flock($fh, LOCK_EX)) {
            @fclose($fh);
            return null;
        }
        return $fh;
    }

    /**
     * 释放锁
     *
     * @param resource|null $fh
     * @return void
     */
    private static function releaseLock($fh): void
    {
        if (is_resource($fh)) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }
    }

    // ---------------------------------------------------------------- HTTP 抓取

    /**
     * 匿名 GET 一个 URL（不带 Cookie）
     *
     * @param string $url
     * @param \Typecho\Config $cfg
     * @param int $timeout 总超时秒数（默认 20，静态页回环抓取用）
     * @param int $connectTimeout 连接超时秒数（默认 5；SSR 片段拉取传更短的值）
     * @return array{0:int,1:?string,2:string} [httpCode, body, error]
     */
    private static function httpGet(string $url, \Typecho\Config $cfg, int $timeout = 20, int $connectTimeout = 5, array $extraHeaders = []): array
    {
        $verify = (string) $cfg->verify_ssl !== '0';

        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_HTTPHEADER => array_merge([
                    'Accept: text/html,application/xhtml+xml',
                    'Cache-Control: no-cache',
                    'Pragma: no-cache',
                ], $extraHeaders),
                CURLOPT_USERAGENT => 'TypechoHub/1.0 (static builder)',
                CURLOPT_ENCODING => '',
                CURLOPT_HEADER => false,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                return [$code, null, $error !== '' ? $error : 'curl error'];
            }
            return [$code, (string) $body, $error];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 1,
                'max_redirects' => 3,
                'header' => "Accept: text/html,application/xhtml+xml\r\nCache-Control: no-cache\r\nUser-Agent: TypechoHub/1.0\r\n" . (empty($extraHeaders) ? '' : implode("\r\n", $extraHeaders) . "\r\n"),
            ],
            'ssl' => [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        $code = 0;
        if (isset($http_response_header[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
        if ($body === false) {
            return [$code, null, 'stream request failed'];
        }
        return [$code, (string) $body, ''];
    }

    /**
     * 服务端请求 Waline 时附带的请求头（Waline 的 SECURE_DOMAINS 会校验 Referer / Origin）
     *
     * @return string[]
     */
    private static function walineHeaders(): array
    {
        return [];
    }

    /**
     * 写错误日志
     *
     * @param string $message
     * @return void
     */
    private static function log(string $message): void
    {
        @error_log('[TypechoHub] ' . $message);
    }
}
