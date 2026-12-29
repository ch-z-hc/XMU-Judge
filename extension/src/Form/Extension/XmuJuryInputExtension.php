<?php declare(strict_types=1);

namespace App\Form\Extension;

use App\Form\Type\{ContestProblemType, ContestType, LanguageType, RejudgingType, TeamCategoryType, TeamType};
use Symfony\Component\Form\{AbstractTypeExtension, FormBuilderInterface, FormEvent, FormEvents};
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\HttpFoundation\RequestStack;

/** 在 Symfony 将表单写入有类型的实体属性前拦下无效值，保留原输入供评委修改。 */
final class XmuJuryInputExtension extends AbstractTypeExtension
{
    private const REQUIRED = [
        ContestType::class => [
            'name' => '请填写比赛名称。',
            'activatetimeString' => '请填写时间。',
            'starttimeString' => '请填写时间。',
            'endtimeString' => '请填写时间。',
        ],
        RejudgingType::class => ['reason' => '请填写重判原因。'],
    ];

    // 对齐 DOMjudge 的字段类型和重判表单的 min / max。
    private const INTEGERS = [
        ContestProblemType::class => ['points' => [0, 4294967295]],
        TeamCategoryType::class => ['sortorder' => [0, 255]],
        TeamType::class => ['penalty' => [-2147483648, 2147483647]],
        ContestType::class => ['goldMedals' => [0, 65535], 'silverMedals' => [0, 65535], 'bronzeMedals' => [0, 65535]],
        RejudgingType::class => ['repeat' => [1, 99], 'overshoot' => [0, 999]],
    ];

    public function __construct(private readonly RequestStack $requests) {}

    public static function getExtendedTypes(): iterable
    {
        return [LanguageType::class, ...array_keys(self::INTEGERS)];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $type = $builder->getType()->getInnerType()::class;
        if ($type === LanguageType::class) {
            $builder->get('timeFactor')->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
                $value = $event->getData();
                if (!is_numeric($value) || (float)$value <= 0) {
                    throw new TransformationFailedException(invalidMessage: '时间倍率必须是大于 0 的数字。');
                }
                // 数据库使用单精度 FLOAT，PHP 的 double 还可能溢出或下溢为零。
                $stored = unpack('f', pack('f', (float)$value))[1];
                if (!is_finite($stored) || $stored <= 0) {
                    throw new TransformationFailedException(invalidMessage: '时间倍率超出可保存范围。');
                }
            });
            return;
        }

        if ($type === RejudgingType::class) {
            $request = $this->requests->getCurrentRequest();
            if ($request?->isXmlHttpRequest() && $request->request->getBoolean('refresh_form')) {
                // 仅为切换比赛刷新题目与队伍，此时并未提交重判原因和次数。
                return;
            }
        }
        foreach (self::REQUIRED[$type] ?? [] as $name => $message) {
            $builder->get($name)->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event) use ($message): void {
                if (preg_match('/^\s*$/u', $event->getData() ?? '')) {
                    throw new TransformationFailedException(invalidMessage: $message);
                }
            });
        }
        foreach (self::INTEGERS[$type] as $name => [$min, $max]) {
            $builder->get($name)->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event) use ($type, $min, $max): void {
                $field = $event->getForm();
                $value = $event->getData();
                if ($value !== null && $value >= $min && $value <= $max) {
                    return;
                }
                if ($type === ContestType::class && !$field->getParent()->get('medalsEnabled')->getData()) {
                    // 关闭奖牌后输入框已隐藏，保留原来的数量。
                    $event->setData($field->getData());
                    return;
                }
                if ($value === null && $type === RejudgingType::class && !$field->isRequired()) {
                    return;
                }
                throw new TransformationFailedException(invalidMessage: "请填写 $min 至 $max 之间的整数。");
            });
        }
    }
}
