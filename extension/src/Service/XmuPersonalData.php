<?php declare(strict_types=1);

namespace App\Service;

use DomainException;
use Symfony\Component\HttpFoundation\InputBag;

final class XmuPersonalData
{
    public const GENDERS = ['男', '女', '其他'];
    public const FULL_NAME_PATTERN = '\p{Unified_Ideograph}+';

    // 注册及之后的资料修改共用这一组规则，学号始终按字符串处理。
    public static function read(InputBag $form): array
    {
        $data = [];
        foreach (['student_number' => 32, 'grade' => 4, 'college' => 100, 'full_name' => 64, 'gender' => 8] as $key => $limit) {
            $value = trim($form->getString($key));
            if (mb_strlen($value) > $limit || !preg_match('/[^\p{Z}\s]/u', $value)
                || preg_match('/[\p{Cc}\p{Cf}]/u', $value)) {
                throw new DomainException('请完整填写姓名、学号、入学年份、学院和性别。');
            }
            $data[$key] = $value;
        }
        if (!preg_match('/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/D', $data['student_number'])) {
            throw new DomainException('学号只能包含数字、英文字母和短横线。');
        }
        if (!preg_match('/^[0-9]{4}$/D', $data['grade']) || (int)$data['grade'] < 1900 || (int)$data['grade'] > (int)date('Y')) {
            throw new DomainException('入学年份应为四位数字，不能晚于今年。');
        }
        if (!in_array($data['gender'], self::GENDERS, true)) {
            throw new DomainException('请选择性别。');
        }
        if (!preg_match('/^' . self::FULL_NAME_PATTERN . '$/uD', $data['full_name'])) {
            throw new DomainException('姓名只能包含汉字。');
        }
        return $data;
    }
}
