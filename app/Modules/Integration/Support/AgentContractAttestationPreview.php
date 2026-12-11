<?php

namespace App\Modules\Integration\Support;

use App\Modules\Commercial\Controllers\Api\V1\CommercialContractController;
use App\Modules\Commercial\Models\Contracts\Contracts;
use App\Modules\Commercial\Support\ContractCustomerDocument;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use stdClass;

final class AgentContractAttestationPreview
{
    public const PACKAGE = 'contract_attestation_preview';

    public const TOOL = 'nexum.contracts.legacy_attestation_preview_status';

    public const DOCUMENT_TYPES = ['Tilbud', 'Avtale'];

    private const PATH = '/api/v1/commercial/contracts/{contract}/customer-document/attestation-preview';

    public static function definitions(): array
    {
        return [self::TOOL => [
            'pack' => self::PACKAGE, 'permission' => self::operation()['permission'], 'principal_kinds' => ['employee'], 'nativeAuthorization' => true,
            'fields' => ['client_id' => 'id', 'contract_id' => 'id', 'document_type' => 'legacy_document_type'],
            'description' => 'Check whether the original staff preview can reconstruct a legacy contract document for review. Returns availability and, when unavailable, a reason.',
        ]];
    }

    public static function operation(): array
    {
        return [
            'method' => 'GET', 'path' => self::PATH,
            'routeName' => 'api.v1.commercial.contracts.customer-document.attestation-preview',
            'action' => CommercialContractController::class.'@attestationPreview',
            'permission' => 'commercial.contract_manage', 'nativeAbilities' => ['commercial.approve'],
            'principalKinds' => ['employee'],
            'parameters' => [
                ['in' => 'path', 'name' => 'contract', 'required' => true],
                ['in' => 'query', 'name' => 'document_type', 'required' => true],
            ],
        ];
    }

    public static function nativeOperations(): array
    {
        return [self::TOOL => ['method' => 'GET', 'path' => self::PATH, 'parity' => ['status' => 'partial',
            'evidence' => 'Original staff preview using the employee’s own approval-scoped token and exact customer and contract grant. Projects availability and a reason when unavailable.']]];
    }

    public static function grants(stdClass $principal): Builder
    {
        return AgentAccessIdentity::grants($principal)->where('tool', self::TOOL)->where('object_id', '>', 0);
    }

    public static function authorize(Request $request, array $args): Contracts
    {
        $principal = app(AgentAccessIdentity::class)->require($request, lock: true);
        $client = (int) $args['client_id'];
        $contract = (int) $args['contract_id'];
        abort_unless(AgentNativeOrganizationExecutor::canInvoke($request, $principal, self::operation())
            && self::grants($principal)->where('client_id', $client)->where('object_id', $contract)->lockForUpdate()->first(), 403);

        return AgentCommercialRecords::contract($client, $contract);
    }

    public static function project(Contracts $contract, string $type, array $result): array
    {
        $identity = ['contract_id' => $contract->id, 'document_type' => $type];
        if ($result['status'] === 409) {
            $reason = match (true) {
                $contract->isEditable() => 'editable_contract',
                app(ContractCustomerDocument::class)->hasStoredSnapshot($contract) => 'stored_snapshot',
                default => 'reconstruction_unavailable',
            };

            return $identity + ['reconstruction_available' => false, 'reason' => $reason];
        }
        abort_unless($result['status'] === 200, $result['status'] >= 400 ? $result['status'] : 502);
        $data = $result['body']['data'] ?? [];
        abort_unless(($data['document_type'] ?? null) === $type
            && ($data['internal_reconstruction']['document']['type'] ?? null) === $type, 502);

        return $identity + ['reconstruction_available' => true];
    }
}
