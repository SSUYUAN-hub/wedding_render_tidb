<?php
// Visual identity only. This does not grant or change any permission.
function sidebar_identity(string $title, string $group): array {
    $styles = [
        'groom' => ['新郎', 'groom-refined', 'ti-star'],
        'bride' => ['新娘', 'bride-refined', 'ti-diamond'],
        'admin' => ['系統管理', 'admin-radiance', ''],
        'coordinator' => ['總召', 'coordinator-halo', 'ti-compass'],
        'gifts' => ['收禮', 'gifts-orbit', 'ti-gift'],
        'reception' => ['接待', 'reception-border', 'ti-heart-handshake'], // G15：Tabler 2.44.0 沒有 ti-handshake
    ];
    foreach ([$title, $group] as $label) {
        foreach ($styles as $key => [$word, $effect, $icon]) {
            if (str_contains($label, $word) || ($key === 'gifts' && str_contains($label, '禮金'))) {
                return [$key, $effect, $icon];
            }
        }
    }
    return ['user', 'general-flow', ''];
}
