<?php

namespace App\View;

final class Select extends Component
{
    /** @param array<int, string> $options valeur => libellé */
    public function __construct(
        private readonly string $name,
        private readonly array $options,
        private readonly int $selected,
        private readonly string $label = '',
    ) {}

    public function render(): string
    {
        $html = '';
        foreach ($this->options as $value => $text) {
            $selected = '';
            if ($value === $this->selected) {
                $selected = ' selected';
            }
            $html .= '<option value="' . $value . '"' . $selected . '>' . $this->e($text) . '</option>';
        }

        return '<select name="' . $this->e($this->name) . '" aria-label="' . $this->e($this->label) . '">'
            . $html
            . '</select>';
    }
}