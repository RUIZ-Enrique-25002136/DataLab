<?php

namespace App\View;

final class Paragraph extends Component
{
    public function __construct(
        public array $children = [],
        public string $class = '',
    ){}
    public function render(): string
    {
        $html = '';
        $html = $this->renderAll($this->children);
        $attr = $this->class !== '' ? ' class="' . $this->e($this->class) . '"' : '';
        return '<p' . $attr . '>' . $html . '</p>';
    }
}