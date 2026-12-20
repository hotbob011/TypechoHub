# TypechoHub 免费版 V1.0

Typecho 文章页静态化 + 结构化数据插件。作者：OldLeo

## 安装

1. 把本文件夹上传到 `<博客目录>/usr/plugins/TypechoHub/`（文件夹名必须是 `TypechoHub`）。
2. 后台 → 插件 → 启用 TypechoHub。
3. 插件设置 →「基础设置」→ 复制页面下方的「Nginx 伪静态规则」，粘贴到宝塔 → 网站 → 设置 → 伪静态（先清空原有内容）并保存。
4. 点「保存设置」，再点「重建全部文章」。
5. 到「环境检测」点「开始检测」，确认各项通过。

`TypechoHub-nginx伪静态规则.conf` 是博客装在 `/blog/` 子目录时的规则示例，实际使用请直接复制插件设置页里自动生成的规则。

## 完整文档

https://github.com/hotbob011/TypechoHub

- 问题反馈：https://github.com/hotbob011/TypechoHub/issues
- 交流咨询：QQ 群 138132604
- 收费版：https://oldleo.com/typechohub/
