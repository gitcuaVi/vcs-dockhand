<?php

declare(strict_types=1);

namespace App\Services\Ami;

/**
 * Một khối phản hồi hoặc sự kiện AMI (các dòng "Key: Value").
 * Giữ cùng tên hàm với PAMI (getKey, getName, isSuccess, getMessage, getEvents)
 * để code nghiệp vụ chép từ mibe chạy nguyên trạng.
 */
final class AmiMessage
{
    /** @var array<string, string> khóa viết thường */
    private readonly array $keys;

    /**
     * @param  array<string, string>  $keys
     * @param  array<int, AmiMessage>  $events  sự kiện thuộc danh sách trả về của Action (EventList)
     */
    public function __construct(array $keys, private readonly array $events = [])
    {
        $this->keys = array_change_key_case($keys, CASE_LOWER);
    }

    public function getKey(string $key): ?string
    {
        return $this->keys[strtolower($key)] ?? null;
    }

    /** Tên sự kiện (Event: ...). */
    public function getName(): string
    {
        return (string) ($this->getKey('Event') ?? '');
    }

    public function isSuccess(): bool
    {
        return strcasecmp((string) $this->getKey('Response'), 'Success') === 0;
    }

    public function getMessage(): string
    {
        return (string) ($this->getKey('Message') ?? '');
    }

    /**
     * @return array<int, AmiMessage>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /**
     * @param  array<int, AmiMessage>  $events
     */
    public function withEvents(array $events): self
    {
        return new self($this->keys, $events);
    }
}
