<?php

/*
 * Outreach letter texts — Chinese (translation of en.php; keep facts and
 * numbers identical). Every other language file follows the English master
 * sentence by sentence and keeps its facts and numbers. Editing any text
 * changes the language's fingerprint: the pipeline stops drafting in that
 * language until the owner approves it again
 * (config outreach.pipeline.approved_templates).
 *
 * Placeholders: {name} {company} {invitation} {phrase}.
 */
return [
    'greeting_person' => '尊敬的{name}：',
    'greeting_team' => '尊敬的{company}团队：',
    'intro' => '我是乌兹别克斯坦花拉子模州州长数字技术与人工智能顾问乌米德别克·朱马尼亚佐夫（Umidbek Jumaniyozov），谨代表州长朱拉别克·拉希莫夫（Jo\'rabek Raximov）致函。',
    'invitation_sentence' => '因此，我们诚邀贵公司考虑在花拉子模州（乌尔根奇）{invitation}。',
    'fallback_hook' => '我们注意到，{company}是一家从事{phrase}的企业。',
    'offer_heading' => '我们可以提供：',
    'offer' => [
        '- 乌兹别克斯坦IT园区（IT Park Uzbekistan）入驻资格：企业所得税和社会税税率为0%，个人所得税税率为7.5%；',
        '- 符合条件的企业可参加IT园区“零风险”（Zero Risk）计划：在各地区提供为期12个月的免费办公场所，以及设备、招聘和培训支持，并部分补偿员工工资成本；',
        '- 花拉子模州政府在办公场所、人员招聘以及与当地高校合作方面提供直接支持。',
    ],
    'portal' => '更多关于花拉子模州、IT园区优惠政策以及如何起步的信息：https://it.digital-xorazm.uz/en/',
    'cta' => '您是否愿意在未来几周内安排一次20分钟的线上通话？我可以向您发送一份简要介绍以及花拉子模州政府的正式邀请函。',
    'followup' => '此前我曾就{company}在花拉子模州设立团队的可能性致函，现再次与您联系。',
    'angles' => [
        'engineering' => '花拉子模州处于UTC+5时区；乌尔根奇国立大学和塔什干信息技术大学乌尔根奇分校每年都培养新的IT人才。许多企业从小型试点团队起步，州政府从第一天起就在办公场所和招聘方面提供帮助。',
        'operations' => '花拉子模州处于UTC+5时区，当地工作时间与欧洲和亚洲的工作时间均有重叠。州政府还在办公场所、招聘和员工培训方面直接提供支持。',
    ],
    'followup_portal' => '有关该地区、IT园区优惠政策及起步步骤的介绍，请见：https://it.digital-xorazm.uz/en/',
    'followup_cta' => '未来几周内安排一次20分钟的线上通话是否方便？我很乐意提前向您发送一份简要介绍。',
    'last_note' => '我理解目前的时机可能并不合适。如果日后贵公司有相关考虑，我很乐意向您发送一份关于花拉子模州及IT园区优惠政策的简要介绍，或在您方便的时间安排一次通话。',
    'last_note_portal' => '在此期间，您可通过以下链接了解花拉子模州及IT园区优惠政策概况：https://it.digital-xorazm.uz/en/',
    'thanks' => '感谢您的关注。',
    'closing' => '顺颂商祺！',
    'industries' => [
        'software' => [
            'invitation' => '设立软件开发中心',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州设立软件开发中心',
            'phrase' => '软件开发',
        ],
        'outsourcing' => [
            'invitation' => '设立软件交付中心，或为现有项目组建本地团队',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州设立软件交付中心',
            'phrase' => 'IT外包',
        ],
        'bpo_kpo' => [
            'invitation' => '设立呼叫中心或业务流程外包（BPO）中心',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州设立呼叫中心/BPO中心',
            'phrase' => '业务流程外包',
        ],
        'logistics_dispatch' => [
            'invitation' => '设立调度与物流支持中心',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州设立调度与物流支持中心',
            'phrase' => '物流与调度服务',
        ],
        'agro_it' => [
            'invitation' => '组建农业科技开发团队',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州组建农业科技开发团队',
            'phrase' => '农业科技',
        ],
        'gamedev' => [
            'invitation' => '组建游戏开发、美术或测试（QA）团队',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州组建游戏开发团队',
            'phrase' => '游戏开发',
        ],
        'other' => [
            'invitation' => '设立技术或服务中心',
            'subject' => '诚邀{company}在乌兹别克斯坦花拉子模州设立技术中心',
            'phrase' => '技术服务',
        ],
    ],
];
