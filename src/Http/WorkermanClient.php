<?php

namespace Webong\Propane\Http;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\Octane;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Laravel\Octane\StreamsGeneratorResponses;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class WorkermanClient implements Client
{
    use StreamsGeneratorResponses;

    public function marshalRequest(RequestContext $context): array
    {
        $request = $context['request'];
        $connection = $context['connection'];
        $server = [
            'REQUEST_METHOD' => $request->method(),
            'REQUEST_URI' => $request->uri(),
            'QUERY_STRING' => $request->queryString(),
            'SERVER_PROTOCOL' => 'HTTP/'.$request->protocolVersion(),
            'SERVER_NAME' => $connection->getLocalIp(),
            'SERVER_PORT' => $connection->getLocalPort(),
            'REMOTE_ADDR' => $connection->getRemoteIp(),
            'REMOTE_PORT' => $connection->getRemotePort(),
        ];

        foreach ($request->header() as $name => $value) {
            if (str_contains($name, '_')) {
                continue;
            }

            $key = strtoupper(str_replace('-', '_', $name));
            $key = in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_'.$key;
            $server[$key] = is_array($value) ? implode(', ', $value) : $value;
        }

        return [Request::createFromBase(new SymfonyRequest(
            $request->get(),
            $request->post(),
            [],
            $request->cookie(),
            $this->uploads($request->file() ?? []),
            $server,
            $request->rawBody(),
        )), $context];
    }

    public function respond(RequestContext $context, OctaneResponse $response): void
    {
        $this->send($context, $response->response, $response->outputBuffer ?? '');
    }

    public function error(Throwable $e, Application $app, Request $request, RequestContext $context): void
    {
        $this->send($context, new Response(
            Octane::formatExceptionForClient($e, $app->make('config')->get('app.debug')),
            500,
            ['Content-Type' => 'text/plain; charset=UTF-8'],
        ));
    }

    private function send(RequestContext $context, Response $response, string $echoed = ''): void
    {
        $head = $context['request']->method() === 'HEAD';
        $hasBody = ! $head && ! $response->isEmpty() && ! $response->isInformational();
        $body = $hasBody ? $echoed.$this->body($response) : '';
        $version = $context['request']->protocolVersion() === '1.0' ? '1.0' : '1.1';
        $connection = strtolower((string) $context['request']->header('connection', ''));
        $close = $context['recycle'] || str_contains($connection, 'close')
            || ($version === '1.0' && $connection !== 'keep-alive')
            || $response->headers->contains('Connection', 'close');

        $response->headers->remove('Transfer-Encoding');
        $response->headers->set('Connection', $close ? 'close' : 'keep-alive');
        if ($hasBody) {
            $response->headers->set('Content-Length', (string) strlen($body));
        } elseif (! $head || $response->isEmpty() || $response->isInformational()) {
            $response->headers->remove('Content-Length');
        }

        $status = $response->getStatusCode();
        $reason = Response::$statusTexts[$status] ?? '';
        $headers = "HTTP/$version $status $reason\r\n";
        foreach ($response->headers->allPreserveCase() as $name => $values) {
            foreach ($values as $value) {
                if (strpbrk($name, ":\r\n") === false && strpbrk($value, "\r\n") === false) {
                    $headers .= "$name: $value\r\n";
                }
            }
        }

        if ($close) {
            $context['connection']->close($headers."\r\n".$body, true);
        } else {
            $context['connection']->send($headers."\r\n".$body, true);
        }
    }

    private function body(Response $response): string
    {
        if (! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse) {
            return (string) $response->getContent();
        }

        if ($response instanceof StreamedResponse) {
            $this->streamGeneratorResponse($response, static function (string $chunk): void {
                echo $chunk;
            });
        }

        ob_start();
        try {
            $response->sendContent();

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function uploads(array $files): array
    {
        return array_map(function (array $file): array|UploadedFile {
            return array_key_exists('tmp_name', $file)
                ? new UploadedFile($file['tmp_name'] ?: '', $file['full_path'] ?? $file['name'], $file['type'], $file['error'], true)
                : $this->uploads($file);
        }, $files);
    }
}
