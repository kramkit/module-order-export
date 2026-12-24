<?php

declare(strict_types=1);

namespace Magento\Framework\App {
    class DeploymentConfig
    {
        public function __construct(private array $values)
        {
        }
        public function get($key)
        {
            return $this->values[$key] ?? null;
        }
    }
}

namespace Magento\Framework\Mail {
    class Address
    {
        public function __construct(public $email, public $name)
        {
        }
    }
    class MimePartInterfaceFactory
    {
        public function create($a)
        {
            \TestMail::$text = $a['content'];
            return new class () {
                public function getMimePart()
                {
                    return 'text';
                }
            };
        }
    }
    class MimeMessageInterfaceFactory
    {
        public function create($a)
        {
            return new class () {
                public function getMimeMessage()
                {
                    return new class () {
                        public function setBody($b)
                        {
                            \TestMail::$body = $b;
                        }
                    };
                }
            };
        }
    }
    class EmailMessageInterfaceFactory
    {
        public function create($a)
        {
            \TestMail::$message = $a;
            return $a;
        }
    }
    class TransportInterfaceFactory
    {
        public function create($a)
        {
            return new class () {
                public function sendMessage()
                {
                    \TestMail::$sent++;
                }
            };
        }
    }
}

namespace Symfony\Component\Mime\Part {
    class DataPart
    {
        public function __construct(public $content, public $name, public $type, public $encoding)
        {
        }
    }
}

namespace Symfony\Component\Mime\Part\Multipart {
    class MixedPart
    {
        public function __construct(public $text, public $attachment)
        {
        }
    }
}

namespace Aws\Exception {
    class AwsException extends \RuntimeException
    {
        public function getStatusCode()
        {
            return 412;
        }
    }
}

namespace Aws\S3 {
    class S3Client
    {
        public static array $calls = [];
        public static string $mode = 'success';
        public function __construct(array $config)
        {
            self::$calls[] = ['config', $config];
        }
        public function putObject(array $args)
        {
            self::$calls[] = ['put', $args];
            if (self::$mode !== 'success') {
                throw new \Aws\Exception\AwsException();
            }
        }
        public function headObject(array $args)
        {
            self::$calls[] = ['head', $args];
            return ['ContentLength' => 7, 'Metadata' => ['sha256' => self::$mode === 'same' ? hash('sha256', 'example') : str_repeat('0', 64)], 'ServerSideEncryption' => 'AES256'];
        }
    }
}

namespace {
    function __($text)
    {
        return $text;
    }
    class TestMail
    {
        public static $body;
        public static string $text = '';
        public static $message;
        public static int $sent = 0;
    }
}
