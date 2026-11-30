我来帮你搜索关于 VitePress 中使用 Mermaid 作图的最新方法和配置。
在 VitePress 中使用 Mermaid 作图，最推荐的方式是使用 **`vitepress-plugin-mermaid`** 插件。以下是完整的配置步骤：

## 1. 安装依赖

```bash
npm i vitepress-plugin-mermaid mermaid -D
```

如果遇到依赖问题（如使用 pnpm），可能还需要安装以下依赖 ：

```bash
npm i -D @braintree/sanitize-url cytoscape cytoscape-cose-bilkent dayjs debug
```

## 2. 配置 VitePress

修改 `.vitepress/config.js`（或 `.mts`）文件，使用 `withMermaid` 包装器 ：

```javascript
// .vitepress/config.js
import { withMermaid } from "vitepress-plugin-mermaid";

// 使用 withMermaid 包装配置
export default withMermaid({
  // 你的原有配置
  title: 'My Docs',
  description: 'Documentation with Mermaid',
  
  // Mermaid 图表配置（可选）
  mermaid: {
    // 参考 https://mermaid.js.org/config/setup/modules/mermaidAPI.html
    theme: 'default',  // 亮色主题
    // darkMode: true  // 暗色模式自动适配
  },
  
  // 插件额外配置（可选）
  mermaidPlugin: {
    class: "mermaid my-custom-class"  // 自定义容器 CSS 类
  }
});
```

## 3. 在 Markdown 中使用

配置完成后，直接在 Markdown 文件中使用 Mermaid 语法 ：

````markdown
## 流程图示例

```mermaid
flowchart TD
    A[开始] --> B{判断}
    B -- 是 --> C[处理1]
    B -- 否 --> D[处理2]
    C --> E[结束]
    D --> E
```

## 时序图示例

```mermaid
sequenceDiagram
    participant 用户
    participant 系统
    用户-&gt;&gt;系统: 发送请求
    系统--&gt;&gt;用户: 返回响应
```

## 类图示例

```mermaid
classDiagram
    class Animal {
        +String name
        +makeSound()
    }
    class Dog {
        +fetch()
    }
    Animal <|-- Dog
```
````

## 4. 常见问题解决

### 暗色主题适配
`vitepress-plugin-mermaid` 会自动检测暗色主题（只要 body 的 class 包含 "dark"），无需额外配置 。

### 依赖预构建问题
如果遇到 `dayjs` 或 `mermaid` 的导入错误，在配置中添加 ：

```javascript
vite: {
  optimizeDeps: {
    include: ['dayjs', 'mermaid', '@braintree/sanitize-url', 'debug', 'cytoscape']
  },
  build: {
    commonjsOptions: {
      include: [/dayjs/, /node_modules/]
    }
  }
}
```

### 与其他插件组合使用
可以与其他 VitePress 插件嵌套使用 ：

```javascript
import { withSidebar } from 'vitepress-sidebar'
import { withMermaid } from 'vitepress-plugin-mermaid'

const config = { /* ... */ }

export default withMermaid(withSidebar(config, [/* sidebar config */]))
```

## 推荐工具

- **在线编辑器**：https://mermaid.live/ - 可以实时预览和调试 Mermaid 图表 
- **官方文档**：https://mermaid.js.org/ - 查看所有图表类型和语法

这样配置后，你的 VitePress 文档就能渲染各种 Mermaid 图表了，包括流程图、时序图、类图、甘特图、饼图等。