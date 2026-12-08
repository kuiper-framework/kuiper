import { withMermaid } from "vitepress-plugin-mermaid";

// 使用 withMermaid 包装配置
export default withMermaid({
  // 站点配置
  title: 'Kuiper Framework',
  // 内部归档文档（审核报告 / 想法 / 流程）不对外发布，排除后不参与构建与死链检查；
  // CONTRIBUTING.md / SECURITY.md 是 GitHub 社区健康文件（从根目录移入 docs/），
  // 只供仓库页面与贡献者阅读，不进站点构建（站内无入口，且会链到已排除的 reviews/）
  srcExclude: ['reviews/**', 'ideas/**', 'superpowers/**', 'TODO.md', 'CONTRIBUTING.md', 'SECURITY.md'],
  description: '现代化的 PHP 微服务框架',
  lang: 'zh-CN',
  base: '/',

  // 主题配置
  themeConfig: {
    // 导航栏
    nav: [
      { text: '快速入门', link: '/guide/getting-started' },
      { text: '核心概念', link: '/concepts/dependency-injection' },
      { text: '模块文档', items: [
        { text: '依赖注入', link: '/modules/di/' },
        { text: 'Web 框架', link: '/modules/web/' },
        { text: 'RPC 框架', link: '/modules/rpc/' },
        { text: '缓存', link: '/modules/cache/' },
        { text: '序列化', link: '/modules/serializer/' },
        { text: '日志', link: '/modules/logger/' },
        { text: '反射', link: '/modules/reflection/' },
        { text: 'Swoole', link: '/modules/swoole/' },
        { text: '后台任务', link: '/modules/task/' },
        { text: '可观测性 (OTel)', link: '/modules/otel/' },
        { text: '弹性组件 (Resilience)', link: '/modules/resilience/' },
        { text: '数据库', link: '/modules/db/' },
        { text: '命令行', link: '/modules/console/' },
        { text: '事件', link: '/modules/event/' },
        { text: '工具', link: '/modules/helper/' },
        { text: 'HTTP 客户端', link: '/modules/http-client/' },
        { text: '运行时', link: '/modules/runtime/' },
      ]},
      { text: '指南', items: [
        { text: '最佳实践', link: '/guide/best-practices' },
        { text: '故障排查', link: '/guide/troubleshooting' },
      ]},
      { text: 'API 参考', link: '/api/attributes' },
    ],

    // 侧边栏
    sidebar: {
      '/concepts/': [
        {
          text: '核心概念',
          items: [
            { text: '依赖注入', link: '/concepts/dependency-injection' },
            { text: '属性系统', link: '/concepts/attributes' },
            { text: '应用生命周期', link: '/concepts/application-lifecycle' },
            { text: '配置系统', link: '/concepts/configuration' },
          ]
        }
      ],
      '/modules/di/': [
        { text: '概述', link: '/modules/di/' },
        { text: '配置指南', link: '/modules/di/container-config' },
        { text: '组件扫描', link: '/modules/di/component-scan' },
        { text: 'Bean 定义', link: '/modules/di/bean-definition' },
        { text: '依赖注入模式', link: '/modules/di/injection-modes' },
        { text: '高级特性', link: '/modules/di/advanced' },
        { text: '测试', link: '/modules/di/testing' },
      ],
      '/modules/web/': [
        { text: '概述', link: '/modules/web/' },
        { text: '路由定义', link: '/modules/web/routing' },
        { text: '控制器', link: '/modules/web/controller' },
        { text: '中间件', link: '/modules/web/middleware' },
        { text: '请求响应', link: '/modules/web/request-response' },
        { text: '视图集成', link: '/modules/web/views' },
        { text: '错误处理', link: '/modules/web/error-handling' },
        { text: '测试', link: '/modules/web/testing' },
      ],
      '/modules/rpc/': [
        { text: '概述', link: '/modules/rpc/' },
        { text: '客户端', link: '/modules/rpc/client' },
        { text: '服务端', link: '/modules/rpc/server' },
        { text: '编解码', link: '/modules/rpc/codec' },
        { text: '传输器', link: '/modules/rpc/transporters' },
        { text: '中间件', link: '/modules/rpc/middleware' },
        { text: '服务发现', link: '/modules/rpc/service-discovery' },
        { text: '连接池', link: '/modules/rpc/connection-pool' },
        { text: 'Swoole 集成', link: '/modules/rpc/swoole-integration' },
        { text: '配置指南', link: '/modules/rpc/configuration' },
        { text: '最佳实践', link: '/modules/rpc/best-practices' },
        { text: '测试', link: '/modules/rpc/testing' },
      ],
      '/modules/cache/': [
        { text: '概述', link: '/modules/cache/' },
        { text: '配置指南', link: '/modules/cache/configuration' },
        { text: 'PSR 实现', link: '/modules/cache/psr-implementation' },
        { text: '缓存驱动', link: '/modules/cache/cache-drivers' },
        { text: '多级缓存', link: '/modules/cache/multi-level-cache' },
        { text: '跨进程一致性', link: '/modules/cache/consistency' },
        { text: '使用最佳实践', link: '/modules/cache/best-practices' },
        { text: '测试', link: '/modules/cache/testing' },
      ],
      '/modules/serializer/': [
        { text: '概述', link: '/modules/serializer/' },
        { text: '配置指南', link: '/modules/serializer/configuration' },
        { text: '标准化器', link: '/modules/serializer/normalizer' },
        { text: 'Valinor 适配器', link: '/modules/serializer/valinor' },
        { text: '测试', link: '/modules/serializer/testing' },
      ],
      '/modules/logger/': [
        { text: '概述', link: '/modules/logger/' },
        { text: '配置指南', link: '/modules/logger/configuration' },
        { text: '处理器和格式化器', link: '/modules/logger/handlers-formatters' },
        { text: '日志处理器', link: '/modules/logger/processors' },
        { text: '测试', link: '/modules/logger/testing' },
      ],
      '/modules/otel/': [
        { text: '概述', link: '/modules/otel/' },
        { text: '配置指南', link: '/modules/otel/configuration' },
        { text: '接入案例：ip-server', link: '/modules/otel/ip-server-example' },
        { text: '从 v0.8 迁移', link: '/modules/otel/migration-from-v0.8' },
        { text: '测试', link: '/modules/otel/testing' },
      ],
      '/modules/reflection/': [
        { text: '概述', link: '/modules/reflection/' },
        { text: '类型解析', link: '/modules/reflection/type-parsing' },
        { text: 'PHPDoc 处理', link: '/modules/reflection/phpdoc-processing' },
        { text: 'ReflectionNamespace', link: '/modules/reflection/reflection-namespace' },
        { text: '测试', link: '/modules/reflection/testing' },
      ],
      '/modules/swoole/': [
        { text: '概述', link: '/modules/swoole/' },
        { text: '安装配置', link: '/modules/swoole/installation' },
        { text: '协程使用', link: '/modules/swoole/coroutine' },
        { text: '连接池', link: '/modules/swoole/connection-pool' },
        { text: '测试', link: '/modules/swoole/testing' },
      ],
      '/modules/resilience/': [
        { text: '概述', link: '/modules/resilience/' },
        { text: '熔断器', link: '/modules/resilience/circuitbreaker' },
        { text: '重试器', link: '/modules/resilience/retry' },
        { text: '中间件', link: '/modules/resilience/middleware' },
        { text: '配置指南', link: '/modules/resilience/configuration' },
        { text: '测试', link: '/modules/resilience/testing' },
      ],
      '/modules/db/': [
        { text: '概述', link: '/modules/db/' },
        { text: '配置指南', link: '/modules/db/configuration' },
        { text: '开发', items: [
          { text: 'CRUD 仓储', link: '/modules/db/crud-repository' },
          { text: '查询构建', link: '/modules/db/query-builder' },
          { text: '类型转换', link: '/modules/db/converters' },
        ]},
        { text: '进阶', items: [
          { text: '事务', link: '/modules/db/transactions' },
          { text: '分片', link: '/modules/db/sharding' },
          { text: '事件与可观测', link: '/modules/db/events-and-observability' },
        ]},
        { text: '测试', link: '/modules/db/testing' },
      ],
      '/modules/console/': [
        { text: '概述', link: '/modules/console/' },
        { text: '配置指南', link: '/modules/console/configuration' },
        { text: '测试', link: '/modules/console/testing' },
      ],
      '/modules/event/': [
        { text: '概述', link: '/modules/event/' },
        { text: '配置指南', link: '/modules/event/configuration' },
        { text: '测试', link: '/modules/event/testing' },
      ],
      '/modules/helper/': [
        { text: '概述', link: '/modules/helper/' },
        { text: '配置指南', link: '/modules/helper/configuration' },
        { text: '测试', link: '/modules/helper/testing' },
      ],
      '/modules/http-client/': [
        { text: '概述', link: '/modules/http-client/' },
        { text: '配置指南', link: '/modules/http-client/configuration' },
        { text: '请求映射', link: '/modules/http-client/request-mapping' },
        { text: '错误处理', link: '/modules/http-client/error-handling' },
        { text: '测试', link: '/modules/http-client/testing' },
      ],
      '/modules/task/': [
        { text: '概述', link: '/modules/task/' },
      ],
      '/modules/runtime/': [
        { text: '概述', link: '/modules/runtime/' },
        { text: '配置指南', link: '/modules/runtime/configuration' },
        { text: '应用生命周期', link: '/modules/runtime/lifecycle' },
        { text: '测试', link: '/modules/runtime/testing' },
      ],
      '/api/': [
        { text: 'API 参考', items: [
          { text: '概览', link: '/api/' },
          { text: '属性参考', link: '/api/attributes' },
          { text: '接口参考', link: '/api/interfaces' },
          { text: '异常类型', link: '/api/exceptions' },
        ]},
      ],
      '/guide/': [
        {
          text: '快速入门',
          items: [
            { text: '开始使用', link: '/guide/getting-started' },
            { text: '安装指南', link: '/guide/installation' },
            { text: '项目结构', link: '/guide/project-structure' },
          ]
        },
        {
          text: '指南',
          items: [
            { text: '最佳实践', link: '/guide/best-practices' },
            { text: '故障排查', link: '/guide/troubleshooting' },
            { text: '示例工程', link: '/guide/examples' },
          ]
        },
        {
          text: '版本与迁移',
          items: [
            { text: 'v0.9 迁移说明', link: '/guide/migration-v0.9' },
            { text: 'v0.9.4 迁移说明（RC）', link: '/guide/migration-v0.9.4' },
            { text: '破坏性变更索引', link: '/guide/breaking-changes' },
            { text: '版本兼容矩阵', link: '/guide/compatibility' },
          ]
        },
      ],
    },

    // 搜索配置
    search: {
      provider: 'local',
      options: {
        locales: {
          zh: {
            translations: {
              button: {
                buttonText: '搜索文档',
                buttonAriaLabel: '搜索文档'
              },
              modal: {
                noResultsText: '无法找到相关结果',
                resetButtonTitle: '清除查询条件',
                footer: {
                  selectText: '选择',
                  navigateText: '切换',
                  closeText: '关闭'
                }
              }
            }
          }
        }
      }
    },

    // 编辑链接
    editLink: {
      pattern: 'https://github.com/kuiper-framework/kuiper/edit/v0.9/docs/:path',
      text: '在 GitHub 上编辑此页'
    },

    // 社交链接
    socialLinks: [
      { icon: 'github', link: 'https://github.com/kuiper-framework/kuiper' }
    ],

    // 页脚
    footer: {
      message: '基于 MIT 许可发布',
      copyright: 'Copyright © 2019-present Kuiper Framework'
    }
  },

  // Markdown 配置
  markdown: {
    lineNumbers: true
  },

  // Mermaid 配置
  mermaid: {
    theme: 'default',
    startOnLoad: false
  },

  // 插件额外配置
  mermaidPlugin: {
    class: "mermaid"
  },

  // 自定义样式和脚本
  head: [
    ['link', { rel: 'stylesheet', href: '/mermaid-zoom.css' }],
    ['script', { src: '/mermaid-zoom.js' }]
  ]
})
