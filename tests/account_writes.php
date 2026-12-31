<?php declare(strict_types=1);

// 只加载类库。模拟另一个请求在当前请求等账号锁期间提交。
namespace App\Service;

use App\Controller\XmuProfileController;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require_once ($argv[1] ?? throw new \RuntimeException('请指定 DOMserver 的 webapp 目录。')) . '/vendor/autoload.php';
foreach (['XmuPersonalData', 'XmuContestRegistration', 'XmuFeedback'] as $name) {
    require_once __DIR__ . "/../extension/src/Service/$name.php";
}
require_once __DIR__ . '/../extension/src/Controller/XmuProfileController.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new \RuntimeException($reason);
    }
}

final class XmuFeedbackImage
{
    public static int $encoded = 0;
    public static function fingerprints(array $files): array { return $files; }
    public static function encode(string $file): string { ++self::$encoded; return $file; }
}

$db = new class extends Connection {
    public array $log = [];
    public array|false $person = false;
    public array|false $pending = false;
    public array $schedule = [];
    public array $recent = [];
    public bool $retry = false;

    public function __construct() {}

    public function transactional($func): mixed
    {
        $this->log[] = 'begin';
        try {
            $result = $func($this);
            $this->log[] = 'commit';
            return $result;
        } catch (\Throwable $e) {
            $this->log[] = 'rollback';
            throw $e;
        }
    }

    public function fetchOne($sql, $params = [], $types = []): mixed
    {
        check($sql === 'SELECT userid FROM `user` WHERE userid = ? FOR UPDATE' && $params === [1], '未锁定当前账号');
        $this->log[] = 'user';
        if ($this->pending) {
            $this->person = $this->pending;
            $this->pending = false;
        }
        return 1;
    }

    public function fetchAssociative($sql, $params = [], $types = []): array|false
    {
        if (str_contains($sql, 'FROM xmu_person')) {
            check(str_ends_with($sql, 'FOR UPDATE') && $params === [1], '资料必须在锁内读取');
            $this->log[] = 'person';
            return $this->person;
        }
        if (str_contains($sql, 'request_key')) {
            return $this->retry && in_array('user', $this->log, true) ? ['thread_id' => 9, 'request_key' => $params[1]] : false;
        }
        check(str_contains($sql, 'sender_id = ? AND created_at >= ?') && $params[0] === 1
            && abs($params[1] - time() + 60) <= 1, '反馈应按当前发送者统计最近 60 秒');
        $this->log[] = 'count';
        [$total, $images] = array_shift($this->recent);
        return compact('total', 'images');
    }

    public function fetchFirstColumn($sql, $params = [], $types = []): array
    {
        return str_contains($sql, 'SELECT teamid FROM xmu_roster') ? [3] : [];
    }

    public function fetchAllKeyValue($sql, $params = [], $types = []): array { return [1 => 2]; }

    public function fetchAllAssociative($sql, $params = [], $types = []): array
    {
        check($params === [[2, 3], [2, 3]], '未核对本人和所在队伍的赛程');
        return $this->schedule;
    }

    public function insert($table, $data, $types = []): int
    {
        $this->log[] = "insert $table";
        if ($table === 'xmu_person') {
            check(!$this->person, '重复插入个人资料');
            $this->person = $data;
        }
        return 1;
    }

    public function update($table, $data, $criteria, $types = []): int
    {
        $this->log[] = "update $table";
        if ($table === 'xmu_person') {
            $this->person = $data + $this->person;
        }
        return 1;
    }

    public function lastInsertId($name = null): string { return '9'; }
};

$container = new Container();
$container->set('security.csrf.token_manager', new class {
    public function isTokenValid(): bool { return true; }
});
$container->set('twig', new Environment(new ArrayLoader(['xmu/partials/profile_body.html.twig' => 'awards'])));
$profile = new XmuProfileController();
$profile->setContainer($container);
$save = static function (string $student, string $name = '选手') use ($db, $profile): Response {
    $db->log = [];
    $request = Request::create('/team/profile/personal', 'POST', [
        '_token' => 'test', 'student_number' => $student, 'full_name' => $name,
        'grade' => '2020', 'college' => '学院', 'gender' => '其他',
    ]);
    $request->attributes->set('xmu', ['category' => 'xmu-solo', 'userId' => 1, 'teamId' => 2]);
    $request->headers->set('X-Requested-With', 'XMLHttpRequest');
    return $profile->savePersonal($request, $db);
};
check($save('001', 'Example')->getStatusCode() === 422 && !$db->person, '首次填写资料也必须使用中文姓名');
foreach (['contest' => 2, 'vp' => 3] as $mode => $teamid) {
    $db->schedule = [compact('mode', 'teamid') + ['cid' => 4, 'starttime' => 0, 'endtime' => PHP_INT_MAX]];
    if (!$db->person) {
        check(json_decode($save('001')->getContent(), true)['completed']
            && $db->log === ['begin', 'user', 'person', 'insert xmu_person', 'commit'], '赛中应可首次补全资料');
        // 第二个请求拿到账号锁时，第一个请求才完成提交。
        $db->pending = $db->person;
        $db->person = false;
    }
    check(json_decode($save('001')->getContent(), true)['completed'] === false
        && $db->log === ['begin', 'user', 'person', 'update xmu_person', 'commit'], '重复保存应读到前一请求的资料');
    $response = $save('002');
    check($response->getStatusCode() === 422 && str_contains($response->getContent(), '修改学号')
        && $db->person['student_number'] === '001' && end($db->log) === 'rollback', "$mode 进行中不得修改学号");
}
$db->schedule[0]['endtime'] = time() - 1;
check($save('002')->isSuccessful() && $db->person['student_number'] === '002', '赛后应可修正学号');
$original = $db->person;
foreach (['Example', '张A', '张三1', '张 三', '张、三', '张😀'] as $invalid) {
    $response = $save('003', $invalid);
    check($response->getStatusCode() === 422 && $response->getContent() === '姓名只能包含汉字。'
        && $db->person === $original, '姓名无效时不得写入任何资料');
}
check($save('002', '張𠮷')->isSuccessful() && $db->person['full_name'] === '張𠮷', '应能保存繁体和生僻汉字');

$feedback = new XmuFeedback($db);
$send = static fn() => $feedback->send(1, false, 0, str_repeat('a', 32), '反馈', ['图片']);
foreach ([[[20, 0]], [[5, 20]], [[19, 0], [20, 0]], [[5, 19], [6, 20]]] as $counts) {
    $db->log = [];
    $db->recent = $counts;
    XmuFeedbackImage::$encoded = 0;
    try {
        $send();
        throw new \RuntimeException('反馈超限后仍可发送');
    } catch (TooManyRequestsHttpException) {
        $fast = count($counts) === 1;
        check($db->log === ($fast ? ['count'] : ['count', 'begin', 'user', 'count', 'rollback'])
            && XmuFeedbackImage::$encoded === (int)!$fast, '反馈限流顺序或转码次数错误');
    }
}
$db->log = [];
$db->recent = [[19, 19], [19, 19]];
check($send() === 9 && end($db->log) === 'commit', '第 20 条消息和第 20 张图片应可发送');
$db->log = [];
$db->retry = true;
$db->recent = [[19, 19], [20, 20]];
check($send() === 9 && !in_array('insert xmu_feedback_message', $db->log, true), '同一请求用尽额度后重试应返回原对话');
echo "资料保存与反馈限流测试通过。\n";
