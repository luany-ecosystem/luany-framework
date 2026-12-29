<?php

namespace Luany\Framework\Storage;

final class FileNotFound extends StorageException
{
    public function __construct(string $path)
    {
        parent::__construct("File [{$path}] does not exist.");
    }
}
