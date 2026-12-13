<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

abstract class GoogleReadClient
{
    public static function callback(): string
    {
        return admin_url('admin-post.php?action=csgs_' . static::SERVICE . '_callback');
    }

    public function configured(): bool
    {
        return defined(static::ID) && defined(static::SECRET)
            && constant(static::ID) && constant(static::SECRET) && function_exists('sodium_crypto_secretbox')
            && (str_starts_with(static::callback(),'https://') || in_array(wp_parse_url(static::callback(),PHP_URL_HOST),['localhost','127.0.0.1'],true));
    }

    private function key(): string
    {
        return hash_hkdf('sha256', wp_salt('secure_auth'),32, 'csgs-' . static::SERVICE . '-' . get_current_blog_id() . constant(static::ID));
    }

    private function grant(): array
    {
        if (!$this->configured()) {
            return [];
        }
        $blob = base64_decode((string) get_option(static::TOKEN,''),true);
        if (!$blob || strlen($blob)<40) {
            return [];
        }
        $plain = sodium_crypto_secretbox_open(substr($blob,24),substr($blob,0,24),$this->key());
        return $plain ? (json_decode($plain,true) ?: []) : [];
    }

    public function connected(): bool
    {
        return !empty($this->grant()['refresh_token']);
    }

    public function forget(): void
    {
        delete_option(static::TOKEN);
        delete_option(static::PROPERTIES);
        delete_transient($this->stateKey());
    }

    private function stateKey(): string
    {
        return 'csgs_' . static::SERVICE . '_state_' . get_current_user_id() . '_' . hash('sha256',wp_get_session_token());
    }

    public function authorization(): string
    {
        if (!$this->configured()) {
            throw new RuntimeException('Configure o cliente OAuth.');
        }
        $state = bin2hex(random_bytes(32));
        set_transient($this->stateKey(),hash('sha256',$state),600);
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'response_type'=>'code','client_id'=>constant(static::ID),'redirect_uri'=>static::callback(),
            'access_type'=>'offline','prompt'=>'consent','state'=>$state,'scope'=>static::SCOPE,
        ],'','&',PHP_QUERY_RFC3986);
    }

    public function authorize(string $state, string $code): void
    {
        $saved = get_transient($this->stateKey());
        if (!$this->configured() || !$saved || !hash_equals($saved,hash('sha256',$state)) || !$code) {
            throw new RuntimeException('Autorização inválida ou expirada.');
        }
        delete_transient($this->stateKey());
        $this->exchange(['grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>static::callback()]);
        delete_option(static::PROPERTIES);
    }

    private function request(string $url, array $args): array
    {
        $response = wp_remote_request($url, $args + ['timeout'=>20,'redirection'=>0,'limit_response_size'=>12*MB_IN_BYTES]);
        $status = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response),true);
        if ($status!==200 || !is_array($data) || isset($data['error'])) {
            $reason = $data['error']['errors'][0]['reason'] ?? '';
            if (in_array($reason,['rateLimitExceeded','userRateLimitExceeded','quotaExceeded'],true)) {
                $status = 429;
            }
            throw new RuntimeException('Falha na API Google.', $status ?: 503);
        }
        return $data;
    }

    private function exchange(array $params): array
    {
        $data = $this->request('https://oauth2.googleapis.com/token', ['method'=>'POST','body'=>$params + [
            'client_id'=>constant(static::ID),'client_secret'=>constant(static::SECRET),
        ]]);
        $grant = ['access_token'=>$data['access_token'] ?? '', 'refresh_token'=>$data['refresh_token'] ?? $params['refresh_token'] ?? '',
            'expires'=>time() + (int) ($data['expires_in'] ?? 3600)];
        if (!$grant['access_token'] || !$grant['refresh_token'] || (isset($data['scope']) && !in_array(static::SCOPE,explode(' ',$data['scope']),true))) {
            throw new RuntimeException('Permissão de leitura ou renovação ausente.',401);
        }
        $nonce = random_bytes(24);
        $blob = base64_encode($nonce . sodium_crypto_secretbox(wp_json_encode($grant),$nonce,$this->key()));
        if (!update_option(static::TOKEN,$blob,false)) {
            throw new RuntimeException('Não foi possível guardar a autorização.');
        }
        return $grant;
    }

    protected function api(string $url, ?array $body = null, bool $renew = false): array
    {
        $grant = $this->grant();
        if (empty($grant['refresh_token'])) {
            throw new RuntimeException('Conecte a conta Google.',401);
        }
        if ($renew || $grant['expires'] < time()+90) {
            $grant = $this->exchange(['grant_type'=>'refresh_token','refresh_token'=>$grant['refresh_token']]);
        }
        $args = ['method'=>$body===null ? 'GET' : 'POST','headers'=>['Authorization'=>'Bearer ' . $grant['access_token']]];
        if ($body!==null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        try {
            return $this->request($url,$args);
        } catch (RuntimeException $error) {
            if ($error->getCode()===401 && !$renew) {
                return $this->api($url,$body,true);
            }
            throw $error;
        }
    }
}
