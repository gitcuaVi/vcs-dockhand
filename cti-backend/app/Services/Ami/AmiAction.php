<?php

declare(strict_types=1);

namespace App\Services\Ami;

/**
 * Một Action gửi tới Asterisk AMI (thay cho các lớp *Action của thư viện PAMI).
 */
final class AmiAction
{
    /**
     * @param  array<string, string|int|bool|null>  $fields
     */
    public function __construct(
        public readonly string $name,
        private array $fields = [],
    ) {}

    /**
     * @param  array<string, string|int|bool|null>  $fields
     */
    public static function make(string $name, array $fields = []): self
    {
        return new self($name, $fields);
    }

    public function withActionId(string $actionId): self
    {
        return new self($this->name, [...$this->fields, 'ActionID' => $actionId]);
    }

    public function actionId(): ?string
    {
        $id = $this->fields['ActionID'] ?? null;

        return $id === null ? null : (string) $id;
    }

    /**
     * Chuỗi gửi lên socket theo định dạng AMI. Trường null hoặc false bị bỏ (như PAMI);
     * giá trị true ghi thành "true".
     */
    public function serialize(): string
    {
        $lines = ['Action: '.$this->name];
        foreach ($this->fields as $key => $value) {
            if ($value === null || $value === false) {
                continue;
            }
            $text = $value === true ? 'true' : (string) $value;
            $lines[] = $key.': '.str_replace(["\r", "\n"], ' ', $text);
        }

        return implode("\r\n", $lines)."\r\n\r\n";
    }
}
