<?php

namespace app\controller;

use think\helper\Str;

class AzureList
{
    public static function images()
    {
        // az vm image list --publisher Canonical --offer UbuntuServer --all --output table
        // az vm image list --publisher Debian --offer debian-11 --all --output table
        // az vm image list --publisher Debian --offer debian-12 --all --output table
        // az vm image list --publisher Debian --offer debian-13 --all --output table
        // az vm image list --publisher MicrosoftWindowsServer --all --output table
        // az vm image list --publisher MicrosoftWindowsDesktop --offer windows-11 --all --output table

        return [
            // Debian series
            'Debian_11' => [
                'display' => 'Debian 11 (gen2)',
                'sku' => '11-gen2',
                'publisher' => 'Debian',
                'version' => 'latest',
                'offer' => 'debian-11',
            ],
            'Debian_11_gen1' => [
                'display' => 'Debian 11',
                'sku' => '11',
                'publisher' => 'Debian',
                'version' => 'latest',
                'offer' => 'debian-11',
            ],
            'Debian_12' => [
                'display' => 'Debian 12 (gen2)',
                'sku' => '12-gen2',
                'publisher' => 'Debian',
                'version' => 'latest',
                'offer' => 'debian-12',
            ],
            'Debian_12_gen1' => [
                'display' => 'Debian 12',
                'sku' => '12',
                'publisher' => 'Debian',
                'version' => 'latest',
                'offer' => 'debian-12',
            ],
            'Debian_13' => [
                'display' => 'Debian 13 (gen2)',
                'sku' => '13-gen2',
                'publisher' => 'Debian',
                'version' => 'latest',
                'offer' => 'debian-13',
            ],
            // Ubuntu series
            'Ubuntu_20_04' => [
                'display' => 'Ubuntu 20.04 (gen2)',
                'sku' => '20_04-lts-gen2',
                'publisher' => 'Canonical',
                'version' => 'latest',
                'offer' => '0001-com-ubuntu-server-focal',
            ],
            'Ubuntu_20_04_gen1' => [
                'display' => 'Ubuntu 20.04',
                'sku' => '20_04-lts',
                'publisher' => 'Canonical',
                'version' => 'latest',
                'offer' => '0001-com-ubuntu-server-focal',
            ],
            'Ubuntu_22_04' => [
                'display' => 'Ubuntu 22.04 (gen2)',
                'sku' => '22_04-lts-gen2',
                'publisher' => 'Canonical',
                'version' => 'latest',
                'offer' => '0001-com-ubuntu-server-jammy',
            ],
            'Ubuntu_22_04_gen1' => [
                'display' => 'Ubuntu 22.04',
                'sku' => '22_04-lts',
                'publisher' => 'Canonical',
                'version' => 'latest',
                'offer' => '0001-com-ubuntu-server-jammy',
            ],
            'Ubuntu_24_04' => [
                'display' => 'Ubuntu 24.04 (gen2)',
                'sku' => 'server',
                'publisher' => 'Canonical',
                'version' => 'latest',
                'offer' => 'ubuntu-24_04-lts',
            ],
            'Ubuntu_24_04_gen1' => [
                'display' => 'Ubuntu 24.04',
                'sku' => 'server-gen1',
                'publisher' => 'Canonical',
                'version' => 'latest',
                'offer' => 'ubuntu-24_04-lts',
            ],
            // WinData series
            'WinData_2025' => [
                'display' => 'Windows Datacenter 2025',
                'sku' => '2025-Datacenter-smalldisk',
                'publisher' => 'MicrosoftWindowsServer',
                'version' => 'latest',
                'offer' => 'WindowsServer',
            ],
            'WinData_2022' => [
                'display' => 'Windows Datacenter 2022',
                'sku' => '2022-Datacenter-smalldisk',
                'publisher' => 'MicrosoftWindowsServer',
                'version' => 'latest',
                'offer' => 'WindowsServer',
            ],
            'WinData_2019' => [
                'display' => 'Windows Datacenter 2019',
                'sku' => '2019-Datacenter-smalldisk',
                'publisher' => 'MicrosoftWindowsServer',
                'version' => 'latest',
                'offer' => 'WindowsServer',
            ],
            // WinDesk series
            'WinDesk_11' => [
                'display' => 'Windows 11 24H2 (gen2)',
                'sku' => 'win11-24h2-pro-zh-cn-g2',
                'publisher' => 'MicrosoftWindowsDesktop',
                'version' => 'latest',
                'offer' => 'Windows-11',
            ],
        ];
    }

    public static function commonImages()
    {
        $images = self::images();
        $keys = [
            'Debian_13',
            'Debian_12',
            'Ubuntu_24_04',
        ];
        $common = [];

        foreach ($keys as $key) {
            if (isset($images[$key])) {
                $common[$key] = $images[$key];
            }
        }

        return $common;
    }

    public static function sizes()
    {
        // https://azureprice.net

        return [
            'Standard_D2s_v3' => [
                'cpu' => '2',
                'memory' => '8',
                'cost' => 0.0960 * 720,
                'acc' => true,
            ],
            'Standard_B1ls' => [
                'cpu' => '1',
                'memory' => '0.5',
                'cost' => 0.0052 * 720,
                'acc' => false,
            ],
            'Standard_B1s' => [
                'cpu' => '1',
                'memory' => '1',
                'cost' => 0.0104 * 720,
                'acc' => false,
            ],
            'Standard_B2ats_v2' => [
                'cpu' => '2',
                'memory' => '1',
                'cost' => 0.0094 * 720,
                'acc' => false,
            ],
            'Standard_B2pts_v2' => [
                'cpu' => '2',
                'memory' => '1',
                'cost' => 0.0094 * 720,
                'acc' => false,
            ],
            'Standard_B2ls_v2' => [
                'cpu' => '2',
                'memory' => '4',
                'cost' => 0.0330 * 720,
                'acc' => false,
            ],
            'Standard_B1ms' => [
                'cpu' => '1',
                'memory' => '2',
                'cost' => 0.0207 * 720,
                'acc' => false,
            ],
            'Standard_B2s' => [
                'cpu' => '2',
                'memory' => '4',
                'cost' => 0.0416 * 720,
                'acc' => false,
            ],
            'Standard_B2ms' => [
                'cpu' => '2',
                'memory' => '8',
                'cost' => 0.0832 * 720,
                'acc' => false,
            ],
            'Standard_B4ms' => [
                'cpu' => '4',
                'memory' => '16',
                'cost' => 0.1660 * 720,
                'acc' => false,
            ],
            'Standard_F1s' => [
                'cpu' => '1',
                'memory' => '2',
                'cost' => 0.0497 * 720,
                'acc' => true,
            ],
            'Standard_F2s_v2' => [
                'cpu' => '2',
                'memory' => '4',
                'cost' => 0.0846 * 720,
                'acc' => true,
            ],
            'Standard_F4s_v2' => [
                'cpu' => '4',
                'memory' => '8',
                'cost' => 0.1690 * 720,
                'acc' => true,
            ],
            'Standard_F8s_v2' => [
                'cpu' => '8',
                'memory' => '16',
                'cost' => 0.3380 * 720,
                'acc' => true,
            ],
            'Standard_DS1_v2' => [
                'cpu' => '1',
                'memory' => '3.5',
                'cost' => 0.0730 * 720,
                'acc' => true,
            ],
            'Standard_DS2_v2' => [
                'cpu' => '2',
                'memory' => '7',
                'cost' => 0.1460 * 720,
                'acc' => true,
            ],
            'Standard_DS3_v2' => [
                'cpu' => '4',
                'memory' => '14',
                'cost' => 0.2930 * 720,
                'acc' => true,
            ],
            'Standard_D1' => [
                'cpu' => '1',
                'memory' => '3.5',
                'cost' => 0.0770 * 720,
                'acc' => false,
            ],
            'Standard_D2' => [
                'cpu' => '2',
                'memory' => '7',
                'cost' => 0.1540 * 720,
                'acc' => false,
            ],
            'Standard_D11' => [
                'cpu' => '2',
                'memory' => '14',
                'cost' => 0.1930 * 720,
                'acc' => false,
            ],
        ];
    }

    public static function commonSizeProfiles(): array
    {
        return [
            ['cpu' => 1.0, 'memory' => 1.0, 'label' => '1C_1G'],
            ['cpu' => 2.0, 'memory' => 2.0, 'label' => '2C_2G'],
            ['cpu' => 2.0, 'memory' => 4.0, 'label' => '2C_4G'],
        ];
    }

    public static function commonSizes(): array
    {
        $common = [];
        foreach (self::sizes() as $name => $size) {
            if ($name === 'Standard_D2s_v3') {
                $common[$name] = $size;
                continue;
            }

            if (!preg_match('/^Standard_B/i', $name)) {
                continue;
            }

            foreach (self::commonSizeProfiles() as $profile) {
                if ((float) $size['cpu'] === $profile['cpu'] && (float) $size['memory'] === $profile['memory']) {
                    $common[$name] = $size;
                    break;
                }
            }
        }

        return $common;
    }

    public static function locations()
    {
        // https://docs.microsoft.com/en-us/rest/api/resources/subscriptions/list-locations

        return [
            // 常用
            'eastasia' => '东亚 中国香港',
            'southeastasia' => '东南亚 新加坡',
            'indonesiacentral' => '印度尼西亚中部 雅加达',
            'malaysiawest' => '马来西亚西部 吉隆坡',
            'newzealandnorth' => '新西兰北部 奥克兰',
            'japaneast' => '日本东部 东京',
            'japanwest' => '日本西部 大阪',
            'koreacentral' => '韩国中部 首尔',
            'koreasouth' => '韩国南部 釜山',
            // 英国
            'uksouth' => '英国南部 伦敦',
            'ukwest' => '英国西部 加的夫',
            // 美国
            'eastus' => '美国东部 弗吉尼亚',
            'westus' => '美国西部 加利福尼亚',
            'eastus2' => '美国东部2 弗吉尼亚',
            'westus2' => '美国西部2 华盛顿',
            'westus3' => '美国西部3 凤凰城',
            'centralus' => '美国中部 爱荷华州',
            'southcentralus' => '美国中南部 德克萨斯州',
            'westcentralus' => '美国中西部 怀俄明州',
            'northcentralus' => '美国中北部 伊利诺伊州',
            // 美洲
            'chilecentral' => '智利中部 圣地亚哥',
            'mexicocentral' => '墨西哥中部 克雷塔罗',
            // 澳大利亚
            'australiaeast' => '澳大利亚东部 新南威尔士州',
            'australiasoutheast' => '澳大利亚东南部 维多利亚',
            'australiacentral' => '澳大利亚中部 堪培拉',
            'australiacentral2' => '澳大利亚中部 2 堪培拉',
            // 加拿大
            'canadaeast' => '加拿大东部 魁北克',
            'canadacentral' => '加拿大中部 多伦多',
            // 欧洲
            'westeurope' => '西欧 荷兰',
            'northeurope' => '北欧 爱尔兰',
            'austriaeast' => '奥地利东部 维也纳',
            'belgiumcentral' => '比利时中部 布鲁塞尔',
            'denmarkeast' => '丹麦东部 哥本哈根',
            'finlandcentral' => '芬兰中部',
            'norwayeast' => '挪威东部 挪威',
            'norwaywest' => '挪威西部 挪威',
            'switzerlandnorth' => '瑞士北部 苏黎世',
            'switzerlandwest' => '瑞士西部 日内瓦',
            'francecentral' => '法国中部 巴黎',
            'francesouth' => '法国南部 马赛',
            'swedencentral' => '瑞典中部 耶夫勒',
            'swedensouth' => '瑞典南部',
            'germanywestcentral' => '德国中西部 法兰克福',
            'germanynorth' => '德国北部 柏林',
            'italynorth' => '意大利北部 米兰',
            'polandcentral' => '波兰中部 华沙',
            'spaincentral' => '西班牙中部 马德里',
            // 印度
            'southindia' => '印度南部 钦奈',
            'jioindiawest' => '印度西部 贾姆纳格尔',
            'centralindia' => '印度中部 浦那',
            'westindia' => '印度西部 孟买',
            // 其他
            'brazilsouth' => '巴西南部 圣保罗州',
            'brazilsoutheast' => '巴西东南部 里约热内卢',
            'southafricanorth' => '南非北部 约翰内斯堡',
            'southafricawest' => '南非西部 开普敦',
            'israelcentral' => '以色列中部',
            'qatarcentral' => '卡塔尔中部 多哈',
            'uaenorth' => '阿联酋北部 迪拜',
            'uaecentral' => '阿联酋中部 阿布扎比',
        ];
    }

    public static function defaultPersonalise()
    {
        $user = Str::random($length = 8);
        $user = Str::lower($user);

        $personalise = [
            'vm_size' => 'Standard_D2s_v3',
            'vm_image' => 'Debian_11',
            'vm_location' => 'eastasia',
            'vm_disk_size' => '32',
            'vm_default_script' => '',
            'vm_default_identity' => $user,
            'vm_default_credentials' => bin2hex(random_bytes(12)) . 'Aa2',
        ];

        return json_encode($personalise);
    }

    public static function diskSizes()
    {
        return [
            '32',
            '64',
            '128',
            '256',
            '512',
            '1024',
            '2048',
            '4095',
        ];
    }

    public static function diskTiers()
    {
        // https://azure.microsoft.com/en-us/pricing/details/managed-disks/

        return [
            'P4' => [
                'diskMBpsReadWrite' => 25,
                'diskIOPSReadWrite' => 120,
            ],
            'P6' => [
                'diskMBpsReadWrite' => 50,
                'diskIOPSReadWrite' => 240,
            ],
            'P10' => [
                'diskMBpsReadWrite' => 100,
                'diskIOPSReadWrite' => 500,
            ],
            'P15' => [
                'diskMBpsReadWrite' => 125,
                'diskIOPSReadWrite' => 1100,
            ],
            'P20' => [
                'diskMBpsReadWrite' => 250,
                'diskIOPSReadWrite' => 2300,
            ],
            'P30' => [
                'diskMBpsReadWrite' => 250,
                'diskIOPSReadWrite' => 5000,
            ],
            'P40' => [
                'diskMBpsReadWrite' => 250,
                'diskIOPSReadWrite' => 7500,
            ],
            'P50' => [
                'diskMBpsReadWrite' => 250,
                'diskIOPSReadWrite' => 7500,
            ],
        ];
    }
}
