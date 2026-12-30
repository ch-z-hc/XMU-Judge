"""离线测试 scripts/build/assist.py 的多厂商协议、JSON 提取与 SSRF 防护。"""
from importlib.util import module_from_spec, spec_from_file_location
import json
from pathlib import Path
import time
from unittest.mock import patch


SPEC = spec_from_file_location('xmu_assist_py', Path(__file__).resolve().parents[1] / 'scripts/build/assist.py')
assist = module_from_spec(SPEC)
SPEC.loader.exec_module(assist)


def test_url_and_ssrf():
    for provider, base in assist.PRESET_BASES.items():
        assert assist.validate_api_url(base, provider, resolve_dns=False) is None
        assert assist.validate_api_url('https://relay.example.com/v1', provider, resolve_dns=False) is None
        assert assist.validate_api_url('https://127.0.0.1/v1', provider, resolve_dns=False) == 'blocked_url'

    assert assist.validate_api_url('https://relay.example.com/v1', 'custom', resolve_dns=False) is None
    assert assist.validate_api_url('https://relay.example.com:8443/v1', 'custom', resolve_dns=False) is None

    for bad in [
        'http://relay.example.com/v1',
        'https://localhost/v1',
        'https://127.0.0.1/v1',
        'https://10.0.0.1/v1',
        'https://172.16.0.1/v1',
        'https://192.168.1.2/v1',
        'https://169.254.169.254/latest',
        'https://100.64.0.1/v1',
        'https://100.74.71.59/v1',
        'https://[::1]/v1',
        'https://[fd7a:115c:a1e0::1]/v1',
        'https://[::ffff:127.0.0.1]/v1',
        'https://xmuxcpc.cn/v1',
        'https://sub.xmuxcpc.cn/v1',
        'https://xmuoj/v1',
        'https://svc.local/v1',
        'https://user:pass@relay.example.com/v1',
        'https://relay.example.com/v1?a=1',
        'https://relay.example.com:22/v1',
    ]:
        assert assist.validate_api_url(bad, 'custom', resolve_dns=False) == 'blocked_url', f'failed to block {bad}'

    # 真实 DNS 解析下也应拦截指向内网或环回的域名。
    assert assist.validate_api_url('https://xmuxcpc.cn/v1', 'custom', resolve_dns=True) == 'blocked_url'
    assert assist.validate_api_url('https://localhost/v1', 'custom', resolve_dns=True) == 'blocked_url'


def test_endpoints():
    assert assist.build_endpoint('https://api.deepseek.com/v1', 'openai', 'deepseek-chat') == 'https://api.deepseek.com/v1/chat/completions'
    assert assist.build_endpoint('https://relay.example.com/v1/chat/completions', 'openai', 'm') == 'https://relay.example.com/v1/chat/completions'
    assert assist.build_endpoint('https://api.anthropic.com/v1', 'anthropic', 'claude-sonnet-4-6') == 'https://api.anthropic.com/v1/messages'
    assert assist.build_endpoint('https://api.anthropic.com', 'anthropic', 'claude-sonnet-4-6') == 'https://api.anthropic.com/v1/messages'
    assert assist.build_endpoint('https://generativelanguage.googleapis.com/v1beta', 'gemini', 'gemini-2.5-pro') == \
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-pro:generateContent'
    assert assist.build_endpoint('https://generativelanguage.googleapis.com', 'gemini', 'gemini-2.5-pro') == \
        'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-pro:generateContent'


def test_json_extract_and_normalize():
    sample = {'summary': 'ok', 'comparison': {'mode': 'standard', 'reason': '唯一输出'}, 'boundary': {'source': 'none', 'index': 0, 'reason': '无'}}
    raw = json.dumps(sample, ensure_ascii=False)
    for wrapped in [
        raw,
        f'```json\n{raw}\n```',
        f'<think>先分析一下\n{{not json}}</think>\n```json\n{raw}\n```',
        f'以下是审查结果：\n{raw}\n谢谢。',
    ]:
        parsed = assist.normalize_reply(assist.extract_json_object(wrapped))
        assert parsed['summary'] == 'ok'
        assert parsed['changes'] == [] and parsed['extraTests'] == [] and parsed['questions'] == []
    assert assist.extract_json_object('not json at all') is None
    assert assist.extract_json_object('[1, 2, 3]') is None


def test_error_classification():
    assert assist.classify_http_error(401, '') == 'auth'
    assert assist.classify_http_error(403, '') == 'auth'
    assert assist.classify_http_error(429, '') == 'rate_limit'
    assert assist.classify_http_error(404, '') == 'model_not_found'
    assert assist.classify_http_error(400, '{"error":{"code":"model_not_found"}}') == 'model_not_found'
    assert assist.classify_http_error(400, 'insufficient_quota') == 'rate_limit'
    assert assist.classify_http_error(400, 'invalid response_format') == 'bad_request'
    assert assist.classify_http_error(503, 'upstream error') == 'server'


def test_protocol_fallbacks():
    reply_json = json.dumps({
        'summary': '已检查',
        'comparison': {'mode': 'standard', 'reason': '答案唯一'},
        'boundary': {'source': 'none', 'index': 0, 'reason': '无'},
        'changes': [], 'questions': [], 'extraTests': [], 'checkerTests': [], 'invalidInputs': [],
    }, ensure_ascii=False)
    req_obj = {'title': 'A+B', 'editable': ['solution']}
    deadline = time.monotonic() + 60

    # OpenAI: json_schema -> json_object -> plain 逐级回退。
    seen = []
    def fake_openai(url, headers, payload, timeout, proxy_url):
        seen.append(payload.get('response_format', {}).get('type', 'plain'))
        if len(seen) < 3:
            return 400, 'response_format unsupported', None
        return 200, {'choices': [{'message': {'content': f'```json\n{reply_json}\n```'}}]}, None

    with patch.object(assist, 'http_post_json', side_effect=fake_openai):
        out = assist.call_api_once(req_obj, '{}', {
            'type': 'api', 'provider': 'openai', 'protocol': 'openai',
            'baseUrl': 'https://api.openai.com/v1', 'model': 'gpt-5', 'apiKey': 'sk-test',
        }, deadline, proxy_url='', resolve_dns=False)
    assert seen == ['json_schema', 'json_object', 'plain']
    assert out['summary'] == '已检查'

    # OpenAI 工具调用应拒收。
    with patch.object(assist, 'http_post_json', return_value=(200, {'choices': [{'message': {'tool_calls': [{'id': '1'}]}}]}, None)):
        out = assist.call_api_once(req_obj, '{}', {
            'type': 'api', 'provider': 'deepseek', 'protocol': 'openai',
            'baseUrl': 'https://api.deepseek.com/v1', 'model': 'deepseek-chat', 'apiKey': 'sk-test',
        }, deadline, proxy_url='', resolve_dns=False)
    assert out == {'error': 'tools'}

    # Anthropic: max_tokens 16384 -> 8192 回退。
    tokens = []
    def fake_anthropic(url, headers, payload, timeout, proxy_url):
        assert headers['x-api-key'] == 'sk-ant-test'
        tokens.append(payload['max_tokens'])
        if payload['max_tokens'] > 8192:
            return 400, 'max_tokens exceeds model limit', None
        return 200, {'content': [{'type': 'text', 'text': reply_json}]}, None

    with patch.object(assist, 'http_post_json', side_effect=fake_anthropic):
        out = assist.call_api_once(req_obj, '{}', {
            'type': 'api', 'provider': 'anthropic', 'protocol': 'anthropic',
            'baseUrl': 'https://api.anthropic.com/v1', 'model': 'claude-sonnet-4-6', 'apiKey': 'sk-ant-test',
        }, deadline, proxy_url='', resolve_dns=False)
    assert tokens == [16384, 8192]
    assert out['summary'] == '已检查'

    # Gemini: schema -> json 回退，且跳过 thought 段落，密钥放在 Header 不放 URL。
    modes = []
    def fake_gemini(url, headers, payload, timeout, proxy_url):
        assert 'AIza-secret' not in url and headers['x-goog-api-key'] == 'AIza-secret'
        cfg = payload.get('generationConfig', {})
        modes.append('schema' if 'responseJsonSchema' in cfg else 'json')
        if len(modes) == 1:
            return 400, 'invalid responseJsonSchema', None
        return 200, {'candidates': [{'content': {'parts': [
            {'thought': True, 'text': 'internal reasoning'},
            {'text': reply_json},
        ]}}]}, None

    with patch.object(assist, 'http_post_json', side_effect=fake_gemini):
        out = assist.call_api_once(req_obj, '{}', {
            'type': 'api', 'provider': 'gemini', 'protocol': 'gemini',
            'baseUrl': 'https://generativelanguage.googleapis.com/v1beta', 'model': 'gemini-2.5-pro', 'apiKey': 'AIza-secret',
        }, deadline, proxy_url='', resolve_dns=False)
    assert modes == ['schema', 'json']
    assert out['summary'] == '已检查'


def test_redirect_blocked():
    handler = assist.NoRedirectHandler()
    try:
        handler.redirect_request(None, None, 302, 'Found', {}, 'http://127.0.0.1:3188/')
    except assist.BlockedRedirectError:
        return
    raise AssertionError('302 重定向未被拦截')


def test_list_models():
    assert assist.build_models_endpoint('https://api.moonshot.cn/v1', 'openai') == 'https://api.moonshot.cn/v1/models'
    assert assist.build_models_endpoint('https://relay.example.com/v1/chat/completions', 'openai') == 'https://relay.example.com/v1/models'
    assert assist.build_models_endpoint('https://api.anthropic.com/v1', 'anthropic') == 'https://api.anthropic.com/v1/models'
    assert assist.build_models_endpoint('https://generativelanguage.googleapis.com/v1beta', 'gemini') == 'https://generativelanguage.googleapis.com/v1beta/models'

    with patch.object(assist, 'http_json', return_value=(200, {'data': [
        {'id': 'kimi-k3.1-pro'}, {'id': 'text-embedding-3'}, {'id': 'kimi-k3.2-flash'}, {'id': 'tts-1'},
    ]}, None)):
        out = assist.list_models_once({
            'provider': 'moonshot', 'protocol': 'openai',
            'baseUrl': 'https://api.moonshot.cn/v1', 'apiKey': 'sk-test',
        }, proxy_url='', resolve_dns=False)
    assert out == {'models': ['kimi-k3.1-pro', 'kimi-k3.2-flash']}

    with patch.object(assist, 'http_json', return_value=(200, {'models': [
        {'name': 'models/gemini-4-carbon', 'supportedGenerationMethods': ['generateContent']},
        {'name': 'models/embedding-001', 'supportedGenerationMethods': ['embedContent']},
        {'name': 'models/gemini-4-neon', 'supportedGenerationMethods': ['generateContent']},
    ]}, None)):
        out = assist.list_models_once({
            'provider': 'gemini', 'protocol': 'gemini',
            'baseUrl': 'https://generativelanguage.googleapis.com/v1beta', 'apiKey': 'AIza-test',
        }, proxy_url='', resolve_dns=False)
    assert out == {'models': ['gemini-4-carbon', 'gemini-4-neon']}

    assert assist.list_models_once({
        'provider': 'custom', 'protocol': 'openai',
        'baseUrl': 'https://127.0.0.1/v1', 'apiKey': 'sk-test',
    }, proxy_url='', resolve_dns=False) == {'error': 'blocked_url'}


if __name__ == '__main__':
    test_url_and_ssrf()
    test_endpoints()
    test_json_extract_and_normalize()
    test_error_classification()
    test_protocol_fallbacks()
    test_redirect_blocked()
    test_list_models()
    print('AI 接口协议、模型列表查询、JSON 解析与 SSRF 防护测试通过。')
