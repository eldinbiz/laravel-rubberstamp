<?php

declare(strict_types=1);

use Eldinbiz\RubberStamp\Http\Middleware\RubberStampBrowserMiddleware;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

it('parses multipart fields, spoofed method, and uploaded files without tempnam', function () {
    $boundary = 'RubberStampBoundary123';
    $payload = implode("\r\n", [
        "--{$boundary}",
        'Content-Disposition: form-data; name="_method"',
        '',
        'PATCH',
        "--{$boundary}",
        'Content-Disposition: form-data; name="title"',
        '',
        'Audit Evidence',
        "--{$boundary}",
        'Content-Disposition: form-data; name="attachment"; filename="report.txt"',
        'Content-Type: text/plain',
        '',
        'Hello RubberStamp',
        "--{$boundary}--",
        '',
    ]);

    $request = Request::create(
        '/upload',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => "multipart/form-data; boundary={$boundary}"],
        $payload,
    );

    $middleware = new RubberStampBrowserMiddleware;
    $capturedRequest = null;

    $response = $middleware->handle($request, function (Request $handledRequest) use (&$capturedRequest): Response {
        $capturedRequest = $handledRequest;

        return new Response('ok');
    });

    /** @var UploadedFile|null $uploadedFile */
    $uploadedFile = $capturedRequest?->file('attachment');

    try {
        expect($response->getContent())->toBe('ok')
            ->and($capturedRequest)->not->toBeNull()
            ->and($capturedRequest?->method())->toBe('PATCH')
            ->and($capturedRequest?->input('title'))->toBe('Audit Evidence')
            ->and($uploadedFile)->toBeInstanceOf(UploadedFile::class)
            ->and($uploadedFile?->getClientOriginalName())->toBe('report.txt')
            ->and($uploadedFile?->getClientMimeType())->toBe('text/plain')
            ->and($uploadedFile?->getContent())->toBe('Hello RubberStamp');
    } finally {
        $pathname = $uploadedFile?->getPathname();

        if (is_string($pathname) && file_exists($pathname)) {
            @unlink($pathname);
        }
    }
});

it('ignores multipart requests without a valid boundary', function () {
    $request = Request::create(
        '/upload',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'multipart/form-data'],
        'raw-body-without-boundary',
    );

    $middleware = new RubberStampBrowserMiddleware;

    $response = $middleware->handle($request, fn (): Response => new Response('ignored'));

    expect($response->getContent())->toBe('ignored')
        ->and($request->request->all())->toBe([])
        ->and($request->files->all())->toBe([]);
});
