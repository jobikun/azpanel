<?php
declare(strict_types=1);

namespace app\service;

use app\controller\AwsApi;
use Aws\Exception\AwsException;
use Throwable;

/** One instance per launch batch. Only resources created by this object may be rolled back. */
final class Ec2LaunchNetwork
{
    private ?string $vpc = null;
    private ?string $subnet = null;
    private ?string $gateway = null;
    private ?string $group = null;
    private bool $attached = false;
    private bool $submitted = false;

    public function __construct(private object $client)
    {
    }

    public function submit(array $plan, array $instance): string
    {
        $launching = false;
        try {
            if ($this->group === null) {
                if ($plan['ipv6']) {
                    $this->vpc = AwsApi::createVpc($this->client);
                    $this->subnet = AwsApi::createSubnet($this->client, $this->vpc);
                    AwsApi::ensureSubnetIpv6CidrBlock($this->client, $this->vpc, $this->subnet, true);
                    $this->gateway = AwsApi::createInternetGateway($this->client);
                    AwsApi::attachInternetGateway($this->client, $this->gateway, $this->vpc);
                    $this->attached = true;
                    AwsApi::modifyVpcAttribute($this->client, $this->vpc);
                    $routeTable = AwsApi::getRouteTableIdForSubnet($this->client, $this->vpc, $this->subnet);
                    AwsApi::createRoute($this->client, $this->gateway, $routeTable);
                }
                $this->group = AwsApi::createSecurityGroup($this->client, 'azpanel-' . bin2hex(random_bytes(8)), $this->vpc);
                AwsApi::authorizeSecurityGroupIngress($this->client, $this->group, $plan['IpPermissions']);
            }
            $launching = true;
            $id = AwsApi::runInstances($this->client, $plan, $instance, $this->group, $this->subnet);
            $this->submitted = true;
            return $id;
        } catch (Throwable $error) {
            // Timeouts, 5xx responses and malformed launch results may already represent a billed VM.
            if (!$this->submitted && (!$launching || self::rejected($error))) {
                $this->rollback();
            }
            throw $error;
        }
    }

    private static function rejected(Throwable $error): bool
    {
        return $error instanceof AwsException && in_array($error->getStatusCode(), [400, 403], true)
            && in_array($error->getAwsErrorCode(), [
                'UnauthorizedOperation', 'AuthFailure', 'InvalidParameterValue', 'InvalidParameterCombination',
                'InstanceLimitExceeded', 'VcpuLimitExceeded', 'Unsupported', 'InvalidAMIID.NotFound',
                'InvalidKeyPair.NotFound', 'InvalidSubnetID.NotFound', 'InvalidGroup.NotFound',
            ], true);
    }

    private function rollback(): void
    {
        $failures = [];
        $remove = function (string $method, array $params) use (&$failures): void {
            try {
                $this->client->$method(['@retries' => 0] + $params);
            } catch (Throwable $error) {
                $failures[] = reset($params);
            }
        };
        if ($this->group) {
            $remove('deleteSecurityGroup', ['GroupId' => $this->group]);
        }
        if ($this->subnet) {
            $remove('deleteSubnet', ['SubnetId' => $this->subnet]);
        }
        if ($this->gateway) {
            if ($this->attached) {
                $remove('detachInternetGateway', ['InternetGatewayId' => $this->gateway, 'VpcId' => $this->vpc]);
            }
            $remove('deleteInternetGateway', ['InternetGatewayId' => $this->gateway]);
        }
        if ($this->vpc) {
            $remove('deleteVpc', ['VpcId' => $this->vpc]);
        }
        if ($failures) {
            $ids = array_filter(array_unique($failures), static fn($id) => preg_match('/^(sg|subnet|igw|vpc)-[0-9a-f]+$/D', $id));
            throw new AwsPanelException('创建失败，部分网络资源清理未确认，请在 AWS 核对 ' . implode('、', $ids));
        }
    }
}
