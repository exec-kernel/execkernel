<?php

declare(strict_types=1);

namespace ExecKernel\Builders;

use ExecKernel\Utils\SdkData;

final class ContextBuilder
{
    private readonly array $values;

    public function __construct(array $values = [])
    {
        $this->values = self::sanitize($values);
    }

    public static function from(array $values = []): self
    {
        return new self($values);
    }

    public function with(string $key, mixed $value): self
    {
        $values=$this->values;
        $values[$key]=$value;
        return new self($values);
    }

    public function remove(string $key): self
    {
        $values=$this->values;
        unset($values[$key]);
        return new self($values);
    }

    public function merge(array $values): self
    {
        return new self(array_replace($this->values,self::sanitize($values)));
    }

    public function toArray(): array
    {
        return $this->values;
    }

    public function toJson(): string
    {
        return json_encode($this->values,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sanitize(array $values):array
    {
        $values=SdkData::context($values);
        foreach($values as $value){
            if(is_scalar($value)||$value===null)continue;
            if(!is_array($value)||!array_is_list($value))SdkData::invalid('context');
            foreach($value as $item)if(!is_scalar($item)&&$item!==null)SdkData::invalid('context');
        }
        return $values;
    }
}
