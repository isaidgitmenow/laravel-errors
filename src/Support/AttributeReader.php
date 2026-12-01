<?php
// file: src/Support/AttributeReader.php

declare(strict_types=1);

namespace Isaidgitmenow\LaravelErrors\Support;

use Isaidgitmenow\LaravelErrors\Attributes\Audit;
use Isaidgitmenow\LaravelErrors\Attributes\DontReport;
use Isaidgitmenow\LaravelErrors\Attributes\ErrorCode;
use Isaidgitmenow\LaravelErrors\Attributes\HttpCode;
use Isaidgitmenow\LaravelErrors\Attributes\LogAs;
use Isaidgitmenow\LaravelErrors\Attributes\RateLimit;
use Isaidgitmenow\LaravelErrors\Attributes\ReportTo;
use Isaidgitmenow\LaravelErrors\Attributes\RetryAfter;
use Isaidgitmenow\LaravelErrors\Attributes\Sensitive;
use Isaidgitmenow\LaravelErrors\Attributes\TranslatedMessage;
use Isaidgitmenow\LaravelErrors\Attributes\WithContext;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Singura clasă care face reflecție pe atributele pachetului.
 * Atributele de clasă se moștenesc: PHP nu le moștenește, dar Handler-ul Laravel aplică map()/dontReport()/level()
 * și subclaselor (instanceof), deci și pachetul trebuie să le vadă pe subclase. Clasa cea mai apropiată câștigă.
 * Produce un array normalizat, serializabil (cache-uibil), fără instanțe de atribute
 * — cu excepția RateLimit, care e readonly și mic; se stochează ca array și se reconstruiește.
 */
final class AttributeReader
{
    /**
     * @param class-string $class
     * @return array<string, mixed>  gol dacă clasa nu are niciun atribut al pachetului
     */
    public function read(string $class): array
    {
        $ref  = new ReflectionClass($class);
        $data = [];

        if ($a = $this->first($ref, HttpCode::class)) {
            $data['http_code'] = $a->newInstance()->code;
        }
        if ($this->first($ref, DontReport::class)) {
            $data['dont_report'] = true;
        }
        if ($a = $this->first($ref, ReportTo::class)) {
            $i = $a->newInstance();
            $data['report_to']              = is_array($i->channels) ? $i->channels : [$i->channels];
            $data['report_to_environments'] = $i->environments;
        }
        if ($a = $this->first($ref, TranslatedMessage::class)) {
            $i = $a->newInstance();
            $data['translated_message'] = ['key' => $i->key, 'params' => $i->params, 'choice' => $i->choice];
        }
        if ($a = $this->first($ref, ErrorCode::class)) {
            $i = $a->newInstance();
            $data['error_code'] = ['code' => $i->code, 'type' => $i->type, 'title' => $i->title];
        }
        if ($a = $this->first($ref, LogAs::class)) {
            $data['log_as'] = $a->newInstance()->level;
        }
        if ($a = $this->first($ref, RetryAfter::class)) {
            $data['retry_after'] = $a->newInstance()->seconds;
        }
        if ($a = $this->first($ref, RateLimit::class)) {
            $i = $a->newInstance();
            $data['rate_limit'] = ['max' => $i->max, 'interval' => $i->intervalInMinutes, 'by' => $i->by];
        }
        if ($a = $this->first($ref, Audit::class)) {
            $i = $a->newInstance();
            $data['audit'] = ['retention' => $i->retention, 'category' => $i->category];
        }

        // #[WithContext] pe clasă: DOAR proprietățile listate explicit. Nicio captură automată — proprietățile publice
        // moștenite (ex. ValidationException::$validator) ar scurge date nemascate în log/Sentry/audit.
        if ($a = $this->first($ref, WithContext::class)) {
            $i = $a->newInstance();
            $data['with_context']           = $i->properties;
            $data['with_context_sensitive'] = $i->sensitive;   // măștile de pe clasă: proprietăți listate + toate metodele
        }
        // #[WithContext] pe metode publice. Măștile de pe metodă se aplică DOAR cheilor întoarse de acea metodă.
        $methods     = [];
        $methodMasks = [];
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            $attrs = $m->getAttributes(WithContext::class);
            if ($attrs === []) {
                continue;
            }
            $methods[] = $m->getName();
            if (($masks = $attrs[0]->newInstance()->sensitive) !== []) {
                $methodMasks[$m->getName()] = $masks;
            }
        }
        if ($methods !== []) {
            $data['with_context_methods'] = $methods;
        }
        if ($methodMasks !== []) {
            $data['with_context_method_sensitive'] = $methodMasks;
        }

        // #[Sensitive] pe proprietăți (inclusiv promovate). Cele ne-publice nu pot fi extrase de context() —
        // le raportăm separat ca validatorul (I-13) să avertizeze.
        $sensitive = [];
        $nonPublic = [];
        foreach ($ref->getProperties() as $p) {
            $attrs = $p->getAttributes(Sensitive::class);
            if ($attrs === []) {
                continue;
            }
            if ($p->isPublic()) {
                $sensitive[$p->getName()] = $attrs[0]->newInstance()->mask;
            } else {
                $nonPublic[] = $p->getName();
            }
        }
        if ($sensitive !== []) {
            $data['sensitive'] = $sensitive;
        }
        if ($nonPublic !== []) {
            $data['sensitive_non_public'] = $nonPublic;
        }

        return $data;
    }

    /**
     * Primul atribut de tipul dat, căutat pe clasă și apoi pe părinți (cea mai apropiată clasă câștigă).
     *
     * @template T of object
     * @param  ReflectionClass<object> $ref
     * @param  class-string<T>         $attribute
     * @return \ReflectionAttribute<T>|null
     */
    private function first(ReflectionClass $ref, string $attribute): ?\ReflectionAttribute
    {
        for ($class = $ref; $class !== false; $class = $class->getParentClass()) {
            $attrs = $class->getAttributes($attribute);
            if ($attrs !== []) {
                return $attrs[0];
            }
        }

        return null;
    }
}
