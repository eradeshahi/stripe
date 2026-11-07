<?php

namespace Tests\Support\Gateways;

use DOMDocument;
use DOMElement;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/** Reads the SOAP calls the bank drivers send and answers them. */
trait FakesSoap
{
    /** @return array{0: string, 1: array<string, string>} the operation and its leaf parameters */
    protected static function soapCall(HttpRequest $request): array
    {
        $doc = new DOMDocument;
        $doc->loadXML($request->body(), LIBXML_NONET);
        $call = $doc->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0)?->firstElementChild;
        $params = [];

        foreach ($call?->getElementsByTagName('*') ?? [] as $element) {
            if ($element instanceof DOMElement && $element->firstElementChild === null) {
                $params[$element->localName] = $element->textContent;
            }
        }

        return [(string) $call?->localName, $params];
    }

    protected static function soapResponse(string $operation, string $inner): PromiseInterface
    {
        return Http::response('<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            ."<ns2:{$operation}Response xmlns:ns2=\"urn:bank\">{$inner}</ns2:{$operation}Response></soap:Body></soap:Envelope>", 200, ['Content-Type' => 'text/xml']);
    }
}
