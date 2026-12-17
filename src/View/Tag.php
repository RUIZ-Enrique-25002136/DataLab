<?php

namespace App\View;

final class Tag extends Component
{
    public function __construct(
        private readonly string $tag,
        private readonly array $children = [],
        private readonly string $class = '',
        private readonly array $attributes = [],
    ) {}

    public function render(): string
    {
        $tag        = $this->e($this->tag);
        $attributes = $this->attributes;

        if ($this->class !== '') {
            $attributes = ['class' => $this->class] + $attributes;
        }

        $attrs = '';
        foreach ($attributes as $name => $value) {
            $attrs .= ' ' . $this->e($name) . '="' . $this->e((string) $value) . '"';
        }

        return "<{$tag}{$attrs}>" . $this->renderAll($this->children) . "</{$tag}>";
    }
}