<?php

// Functions and constants

namespace {

}
namespace VocalStack {
    if(!function_exists('\\VocalStack\\paceRealtime')){
        function paceRealtime(...$args) {
            return \VocalStack\WP\Vendor\VocalStack\paceRealtime(...func_get_args());
        }
    }
}


namespace VocalStack\WP\Vendor {

    use BrianHenryIE\Strauss\Types\AutoloadAliasInterface;

    /**
     * @see AutoloadAliasInterface
     *
     * @phpstan-type ClassAliasArray array{'type':'class',isabstract:bool,classname:string,namespace?:string,extends:string,implements:array<string>}
     * @phpstan-type InterfaceAliasArray array{'type':'interface',interfacename:string,namespace?:string,extends:array<string>}
     * @phpstan-type TraitAliasArray array{'type':'trait',traitname:string,namespace?:string,use:array<string>}
     * @phpstan-type EnumAliasArray array{'type':'enum',enumname:string,namespace?:string,concrete:string}
     * @phpstan-type AutoloadAliasArray array<string,ClassAliasArray|InterfaceAliasArray|TraitAliasArray|EnumAliasArray>
     */
    class AliasAutoloader
    {
        private string $includeFilePath;

        /**
         * @var AutoloadAliasArray
         */
        private array $autoloadAliases = array (
  'VocalStack\\Connect\\Pkce' => 
  array (
    'type' => 'class',
    'classname' => 'Pkce',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Connect',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Connect\\Pkce',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\ConnectionException' => 
  array (
    'type' => 'class',
    'classname' => 'ConnectionException',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\ConnectionException',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\CurlHttpClient' => 
  array (
    'type' => 'class',
    'classname' => 'CurlHttpClient',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\CurlHttpClient',
    'implements' => 
    array (
      0 => 'VocalStack\\Http\\HttpClient',
    ),
  ),
  'VocalStack\\Http\\HttpResponse' => 
  array (
    'type' => 'class',
    'classname' => 'HttpResponse',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\HttpResponse',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\MultipartBody' => 
  array (
    'type' => 'class',
    'classname' => 'MultipartBody',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\MultipartBody',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\MultipartPart' => 
  array (
    'type' => 'class',
    'classname' => 'MultipartPart',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\MultipartPart',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\Transport' => 
  array (
    'type' => 'class',
    'classname' => 'Transport',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\Transport',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\WebSocket' => 
  array (
    'type' => 'class',
    'classname' => 'WebSocket',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\WebSocket',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\WebSocketRefused' => 
  array (
    'type' => 'class',
    'classname' => 'WebSocketRefused',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\WebSocketRefused',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\WebSocketTap' => 
  array (
    'type' => 'class',
    'classname' => 'WebSocketTap',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\WebSocketTap',
    'implements' => 
    array (
      0 => 'WebSocket\\Middleware\\ProcessHttpIncomingInterface',
    ),
  ),
  'VocalStack\\Http\\WebSocketTimeout' => 
  array (
    'type' => 'class',
    'classname' => 'WebSocketTimeout',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Http',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\WebSocketTimeout',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Realtime' => 
  array (
    'type' => 'class',
    'classname' => 'Realtime',
    'isabstract' => false,
    'namespace' => 'VocalStack',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Realtime',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\RealtimeSession' => 
  array (
    'type' => 'class',
    'classname' => 'RealtimeSession',
    'isabstract' => false,
    'namespace' => 'VocalStack',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\RealtimeSession',
    'implements' => 
    array (
      0 => 'IteratorAggregate',
    ),
  ),
  'VocalStack\\RealtimeTranscript' => 
  array (
    'type' => 'class',
    'classname' => 'RealtimeTranscript',
    'isabstract' => false,
    'namespace' => 'VocalStack',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\RealtimeTranscript',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Billing' => 
  array (
    'type' => 'class',
    'classname' => 'Billing',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Billing',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Broadcasts' => 
  array (
    'type' => 'class',
    'classname' => 'Broadcasts',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Broadcasts',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Connect' => 
  array (
    'type' => 'class',
    'classname' => 'Connect',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Connect',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Corrections' => 
  array (
    'type' => 'class',
    'classname' => 'Corrections',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Corrections',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Events' => 
  array (
    'type' => 'class',
    'classname' => 'Events',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Events',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Group' => 
  array (
    'type' => 'class',
    'classname' => 'Group',
    'isabstract' => true,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Group',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Languages' => 
  array (
    'type' => 'class',
    'classname' => 'Languages',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Languages',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Me' => 
  array (
    'type' => 'class',
    'classname' => 'Me',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Me',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Meta' => 
  array (
    'type' => 'class',
    'classname' => 'Meta',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Meta',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\ParentResource' => 
  array (
    'type' => 'class',
    'classname' => 'ParentResource',
    'isabstract' => true,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\ParentResource',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Rtmp' => 
  array (
    'type' => 'class',
    'classname' => 'Rtmp',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Rtmp',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Search' => 
  array (
    'type' => 'class',
    'classname' => 'Search',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Search',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\ShareLinks' => 
  array (
    'type' => 'class',
    'classname' => 'ShareLinks',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\ShareLinks',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\SpeakerInvites' => 
  array (
    'type' => 'class',
    'classname' => 'SpeakerInvites',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\SpeakerInvites',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Speakers' => 
  array (
    'type' => 'class',
    'classname' => 'Speakers',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Speakers',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Tags' => 
  array (
    'type' => 'class',
    'classname' => 'Tags',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Tags',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Transcriptions' => 
  array (
    'type' => 'class',
    'classname' => 'Transcriptions',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Transcriptions',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Uploads' => 
  array (
    'type' => 'class',
    'classname' => 'Uploads',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Uploads',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Resources\\Voices' => 
  array (
    'type' => 'class',
    'classname' => 'Voices',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Resources',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Resources\\Voices',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Upload' => 
  array (
    'type' => 'class',
    'classname' => 'Upload',
    'isabstract' => false,
    'namespace' => 'VocalStack',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Upload',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\VocalStack' => 
  array (
    'type' => 'class',
    'classname' => 'VocalStack',
    'isabstract' => false,
    'namespace' => 'VocalStack',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\VocalStack',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\VocalStackException' => 
  array (
    'type' => 'class',
    'classname' => 'VocalStackException',
    'isabstract' => false,
    'namespace' => 'VocalStack',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\VocalStackException',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\ConnectTest' => 
  array (
    'type' => 'class',
    'classname' => 'ConnectTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\ConnectTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\CurlHttpClientTest' => 
  array (
    'type' => 'class',
    'classname' => 'CurlHttpClientTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\CurlHttpClientTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\HeartbeatTest' => 
  array (
    'type' => 'class',
    'classname' => 'HeartbeatTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\HeartbeatTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\HelpersTest' => 
  array (
    'type' => 'class',
    'classname' => 'HelpersTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\HelpersTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\OpenEnumsTest' => 
  array (
    'type' => 'class',
    'classname' => 'OpenEnumsTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\OpenEnumsTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\PagingTest' => 
  array (
    'type' => 'class',
    'classname' => 'PagingTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\PagingTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\PlayerTest' => 
  array (
    'type' => 'class',
    'classname' => 'PlayerTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\PlayerTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\RealtimeTest' => 
  array (
    'type' => 'class',
    'classname' => 'RealtimeTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\RealtimeTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\ReconnectTest' => 
  array (
    'type' => 'class',
    'classname' => 'ReconnectTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\ReconnectTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\ResendTest' => 
  array (
    'type' => 'class',
    'classname' => 'ResendTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\ResendTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\MidFile' => 
  array (
    'type' => 'class',
    'classname' => 'MidFile',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\MidFile',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\RetryTest' => 
  array (
    'type' => 'class',
    'classname' => 'RetryTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\RetryTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\Support\\FakeHttpClient' => 
  array (
    'type' => 'class',
    'classname' => 'FakeHttpClient',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests\\Support',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\Support\\FakeHttpClient',
    'implements' => 
    array (
      0 => 'VocalStack\\Http\\HttpClient',
    ),
  ),
  'VocalStack\\Tests\\Support\\WsServer' => 
  array (
    'type' => 'class',
    'classname' => 'WsServer',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests\\Support',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\Support\\WsServer',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\UploadTest' => 
  array (
    'type' => 'class',
    'classname' => 'UploadTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\UploadTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\UploadsTest' => 
  array (
    'type' => 'class',
    'classname' => 'UploadsTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\UploadsTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Tests\\WebSocketTest' => 
  array (
    'type' => 'class',
    'classname' => 'WebSocketTest',
    'isabstract' => false,
    'namespace' => 'VocalStack\\Tests',
    'extends' => 'VocalStack\\WP\\Vendor\\VocalStack\\Tests\\WebSocketTest',
    'implements' => 
    array (
    ),
  ),
  'VocalStack\\Http\\HttpClient' => 
  array (
    'type' => 'interface',
    'interfacename' => 'HttpClient',
    'namespace' => 'VocalStack\\Http',
    'extends' => 
    array (
      0 => 'VocalStack\\WP\\Vendor\\VocalStack\\Http\\HttpClient',
    ),
  ),
);

        public function __construct()
        {
            $this->includeFilePath = __DIR__ . '/autoload_alias.php';
        }

        /**
         * @param string $class
         */
        public function autoload($class): void
        {
            if (!isset($this->autoloadAliases[$class])) {
                return;
            }
            switch ($this->autoloadAliases[$class]['type']) {
                case 'class':
                        $this->load(
                            $this->classTemplate(
                                $this->autoloadAliases[$class]
                            )
                        );
                    break;
                case 'interface':
                    $this->load(
                        $this->interfaceTemplate(
                            $this->autoloadAliases[$class]
                        )
                    );
                    break;
                case 'trait':
                    $this->load(
                        $this->traitTemplate(
                            $this->autoloadAliases[$class]
                        )
                    );
                    break;
                case 'enum':
                    // Enums are final so cannot be aliased with an `extends` shim like classes are; `class_alias()`
                    // makes the original name a true alias of the renamed enum, preserving case identity (`===`),
                    // `match` arms, `::cases()`, `::from()` and `instanceof` the enum itself. Unlike the class shim,
                    // the alias does not implement the enum's original interface names, so `instanceof` against an
                    // original interface name is false. Enums require PHP 8.1, but this only executes when an enum
                    // is autoloaded by its original name, i.e. on a runtime already using enums.
                    \class_alias(
                        $this->autoloadAliases[$class]['concrete'],
                        $class
                    );
                    break;
                default:
                    // Never.
                    break;
            }
        }

        private function load(string $includeFile): void
        {
            file_put_contents($this->includeFilePath, $includeFile);
            include $this->includeFilePath;
            file_exists($this->includeFilePath) && unlink($this->includeFilePath);
        }

        /**
         * @param ClassAliasArray $class
         */
        private function classTemplate(array $class): string
        {
            $abstract = $class['isabstract'] ? 'abstract ' : '';
            $classname = $class['classname'];
            if (isset($class['namespace'])) {
                $namespace = "namespace {$class['namespace']};";
                $extends = '\\' . $class['extends'];
                $implements = empty($class['implements']) ? ''
                : ' implements \\' . implode(', \\', $class['implements']);
            } else {
                $namespace = '';
                $extends = $class['extends'];
                $implements = !empty($class['implements']) ? ''
                : ' implements ' . implode(', ', $class['implements']);
            }
            return <<<EOD
                <?php
                $namespace
                $abstract class $classname extends $extends $implements {}
                EOD;
        }

        /**
         * @param InterfaceAliasArray $interface
         */
        private function interfaceTemplate(array $interface): string
        {
            $interfacename = $interface['interfacename'];
            $namespace = isset($interface['namespace'])
            ? "namespace {$interface['namespace']};" : '';
            $extends = isset($interface['namespace'])
            ? '\\' . implode('\\ ,', $interface['extends'])
            : implode(', ', $interface['extends']);
            return <<<EOD
                <?php
                $namespace
                interface $interfacename extends $extends {}
                EOD;
        }

        /**
         * @param TraitAliasArray $trait
         */
        private function traitTemplate(array $trait): string
        {
            $traitname = $trait['traitname'];
            $namespace = isset($trait['namespace'])
            ? "namespace {$trait['namespace']};" : '';
            $uses = isset($trait['namespace'])
            ? '\\' . implode(';' . PHP_EOL . '    use \\', $trait['use'])
            : implode(';' . PHP_EOL . '    use ', $trait['use']);
            return <<<EOD
                <?php
                $namespace
                trait $traitname { 
                    use $uses; 
                }
                EOD;
        }
    }

    spl_autoload_register([ new AliasAutoloader(), 'autoload' ]);
}
