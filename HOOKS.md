# Mloun Translate — 扩展钩子（PRO 插件用）

免费版是核心，PRO 作为独立插件挂在下面这些钩子上。所有钩子都有默认值，**不装 PRO 时行为完全不变**。

## 1. 目标语言数量

```php
add_filter( 'mt_max_langs', function () {
    return -1; // -1 或 0 = 不限；正数 = 上限
} );
```

免费默认：`MT_MAX_LANGS`（2）。前后端都会读这个值 —— 勾选框自动禁用、保存时截断，两处都生效。

## 2. 前台可视化编辑器角色

```php
add_filter( 'mt_editor_roles', function ( $roles ) {
    $roles[] = 'editor';
    $roles[] = 'shop_manager';
    return $roles;
} );
```

免费默认：`array( 'administrator' )`。

## 3. PRO 选项卡内容

```php
add_action( 'mt_admin_pro_tab', function () {
    echo '<p>你的 PRO 状态、授权信息、模块开关…</p>';
} );
```

免费版会先渲染默认的「PRO 版本规划」清单，再输出这个钩子的内容。

## 4. 建议后续新增的钩子（尚未实现）

```php
// 服务商列表：PRO 可挂私有/自建翻译服务
apply_filters( 'mt_providers', $providers );

// 整段优先开关
apply_filters( 'mt_block_first', true );

// 按页面/CPT 取词条（需 wp_mt_usage 表）
apply_filters( 'mt_usage_scope', $scope, $post_id );
```

## 5. PRO 插件启动约定

```php
add_action( 'plugins_loaded', function () {
    if ( ! class_exists( 'MT_Languages' ) ) {
        return; // 主插件未激活 → 静默休眠
    }
    // 注册 filter / 模块
}, 20 );
```

版本要求写在 PRO 插件头部：

```php
/**
 * Requires Plugins: mloun-translate
 */
```
