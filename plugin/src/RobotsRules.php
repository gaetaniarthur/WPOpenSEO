<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class RobotsRules
{
    public static function test(string $text, string $path, string $userAgent): array
    {
        $groups = [];
        $agents = [];
        $rules = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $directive = trim(explode('#', $line, 2)[0]);
            [$name, $value] = array_pad(explode(':', $directive, 2), 2, '');
            $name = strtolower(trim($name));
            $value = trim($value);
            if ($name === 'user-agent' && $value !== '') {
                if ($rules !== []) {
                    $groups[] = [$agents, $rules];
                    $agents = $rules = [];
                }
                $agents[] = strtolower($value);
            } elseif ($agents !== [] && in_array($name, ['allow', 'disallow'], true)) {
                $rules[] = [$name, $value];
            }
        }
        $groups[] = [$agents, $rules];

        $specificity = -1;
        $candidates = [];
        foreach ($groups as [$agents, $groupRules]) {
            foreach ($agents as $agent) {
                if ($agent !== '*' && stripos($userAgent, $agent) === false) {
                    continue;
                }
                $weight = $agent === '*' ? 0 : strlen($agent);
                if ($weight > $specificity) {
                    $candidates = [];
                    $specificity = $weight;
                }
                if ($weight === $specificity) {
                    $candidates[] = $groupRules;
                }
            }
        }
        $best = -1;
        $answer = ['allowed' => true, 'rule' => ''];
        foreach ($candidates as $groupRules) {
            foreach ($groupRules as [$directive, $pattern]) {
                if ($pattern === '' || strlen($pattern) > 2048 || $pattern[0] !== '/') {
                    continue;
                }
                $end = str_ends_with($pattern, '$');
                $literal = $end ? substr($pattern, 0, -1) : $pattern;
                $length = strlen(str_replace('*', '', $literal));
                if ($length < $best || ($length === $best && $directive !== 'allow')) {
                    continue;
                }
                $regex = str_replace('\*', '.*', preg_quote($literal, '~'));
                if (preg_match('~(*LIMIT_MATCH=10000)\A' . $regex . ($end ? '\z' : '') . '~', $path) === 1) {
                    $best = $length;
                    $answer = ['allowed' => $directive === 'allow', 'rule' => ucfirst($directive) . ': ' . $pattern];
                }
            }
        }
        return $answer;
    }
}
