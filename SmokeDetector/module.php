<?php

declare(strict_types=1);

class HeimanSmokeDetector extends IPSModuleStrict
{
    private const IDENT_MAP = [
        'z2m_ac_status'                 => 'ACStatus',
        'ac_status'                     => 'ACStatus',
        'z2m_battery'                   => 'Battery',
        'battery'                       => 'Battery',
        'z2m_battery_defect'            => 'BatteryDefect',
        'battery_defect'                => 'BatteryDefect',
        'z2m_battery_low'               => 'BatteryLow',
        'battery_low'                   => 'BatteryLow',
        'z2m_chamber_contamination'     => 'ChamberContamination',
        'chamber_contamination'         => 'ChamberContamination',
        'z2m_fault_state'               => 'FaultState',
        'fault_state'                   => 'FaultState',
        'z2m_heartbeat_indicator'       => 'HeartbeatIndicator',
        'heartbeat_indicator'           => 'HeartbeatIndicator',
        'z2m_interconnectable'          => 'Interconnectable',
        'interconnectable'              => 'Interconnectable',
        'z2m_last_seen'                 => 'LastSeen',
        'last_seen'                     => 'LastSeen',
        'z2m_link_available'            => 'LinkAvailable',
        'link_available'                => 'LinkAvailable',
        'z2m_linkquality'               => 'LinkQuality',
        'linkquality'                   => 'LinkQuality',
        'z2m_muted'                     => 'Muted',
        'muted'                         => 'Muted',
        'z2m_restore_reports'           => 'RestoreReports',
        'restore_reports'               => 'RestoreReports',
        'z2m_siren_for_automation_only' => 'SirenForAutomationOnly',
        'siren_for_automation_only'     => 'SirenForAutomationOnly',
        'z2m_smoke'                     => 'Smoke',
        'smoke'                         => 'Smoke',
        'z2m_smoke_level'               => 'SmokeLevel',
        'smoke_level'                   => 'SmokeLevel',
        'z2m_smoke_unit'                => 'SmokeUnit',
        'smoke_unit'                    => 'SmokeUnit',
        'z2m_supervision_reports'       => 'SupervisionReports',
        'supervision_reports'           => 'SupervisionReports',
        'z2m_tamper'                    => 'Tamper',
        'tamper'                        => 'Tamper',
        'z2m_temperature'               => 'Temperature',
        'temperature'                   => 'Temperature',
        'z2m_temperature_offset'        => 'TemperatureOffset',
        'temperature_offset'            => 'TemperatureOffset',
        'z2m_temporary_mute'            => 'TemporaryMute',
        'temporary_mute'                => 'TemporaryMute',
        'z2m_test'                      => 'Test',
        'test'                          => 'Test',
        'z2m_trouble'                   => 'Trouble',
        'trouble'                       => 'Trouble',
    ];

    public function Create(): void
    {
        parent::Create();

        $this->SetVisualizationType(1);

        $this->RegisterPropertyInteger('SourceInstanceID', 0);
        $this->RegisterPropertyBoolean('ForwardActionsToSource', true);
        $this->RegisterPropertyString('TriggerVariables', '[]');

        $this->RegisterAttributeBoolean('ExternalTriggerActive', false);
        $this->RegisterAttributeBoolean('ManualMuteActive', false);
        $this->RegisterAttributeBoolean('ManualTestActive', false);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->UnregisterAllMessages();

        $sourceId = $this->ReadPropertyInteger('SourceInstanceID');
        $sourceValid = $sourceId > 0 && IPS_InstanceExists($sourceId);
        $this->SetStatus($sourceValid ? 102 : 201);

        if ($sourceValid) {
            foreach (array_keys($this->GetSourceVariableMap($sourceId)) as $sourceVarId) {
                $this->RegisterMessage($sourceVarId, VM_UPDATE);
            }
        }

        foreach ($this->GetTriggerVariableIDs() as $triggerId) {
            if ($triggerId > 0 && IPS_VariableExists($triggerId)) {
                $this->RegisterMessage($triggerId, VM_UPDATE);
            }
        }

        $this->EvaluateTriggers(false);
        $this->PushVisualizationUpdate();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message !== VM_UPDATE) {
            return;
        }

        $sourceId = $this->ReadPropertyInteger('SourceInstanceID');
        $map = ($sourceId > 0 && IPS_InstanceExists($sourceId))
            ? $this->GetSourceVariableMap($sourceId)
            : [];

        if (isset($map[$SenderID])) {
            if ($map[$SenderID] === 'Smoke' && (bool)GetValue($SenderID)) {
                $this->WriteAttributeBoolean('ManualMuteActive', false);
            }
            $this->PushVisualizationUpdate();
            return;
        }

        if (in_array($SenderID, $this->GetTriggerVariableIDs(), true)) {
            $this->EvaluateTriggers(true);
        }
    }

    public function SyncFromSource(): void
    {
        $this->PushVisualizationUpdate();
    }

    public function GetVisualizationTile(): string
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        return $html === false ? '' : $html;
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        match ($Ident) {
            'Test', 'TriggerTest' => $this->TriggerTest(),
            'Mute', 'MutedAction' => $this->MuteAlarm(),
            default => throw new Exception('Unbekannte Aktion: ' . $Ident),
        };
    }

    public function TriggerTest(): void
    {
        $this->WriteAttributeBoolean('ManualTestActive', true);

        if ($this->ReadPropertyBoolean('ForwardActionsToSource')) {
            $varId = $this->FindSourceVariableByKeys(['test', 'siren_for_automation_only']);
            if ($varId > 0) {
                $this->WriteToSourceVariable($varId, true);
            }
        }

        $this->PushVisualizationUpdate();
    }

    public function MuteAlarm(): void
    {
        $this->WriteAttributeBoolean('ExternalTriggerActive', false);
        $this->WriteAttributeBoolean('ManualTestActive', false);
        $this->WriteAttributeBoolean('ManualMuteActive', true);

        if ($this->ReadPropertyBoolean('ForwardActionsToSource')) {
            $varId = $this->FindSourceVariableByKeys(['muted', 'temporary_mute']);
            if ($varId > 0) {
                $this->WriteToSourceVariable($varId, true);
            }
        }

        $this->PushVisualizationUpdate();
    }

    /**
     * @return array<int, string> [sourceVarId => targetKey]
     */
    private function GetSourceVariableMap(int $sourceId): array
    {
        $map = [];
        foreach (IPS_GetChildrenIDs($sourceId) as $childId) {
            if (!IPS_VariableExists($childId)) {
                continue;
            }
            $obj = IPS_GetObject($childId);
            $ident = strtolower(trim((string)($obj['ObjectIdent'] ?? '')));
            $name = strtolower(trim((string)($obj['ObjectName'] ?? '')));

            foreach (self::IDENT_MAP as $key => $targetKey) {
                if ($ident === $key || str_contains($ident, $key) || $name === $key) {
                    $map[$childId] = $targetKey;
                    break;
                }
            }
        }
        return $map;
    }

    private function FindSourceVariableByTarget(string $targetKey): int
    {
        $sourceId = $this->ReadPropertyInteger('SourceInstanceID');
        if ($sourceId <= 0 || !IPS_InstanceExists($sourceId)) {
            return 0;
        }
        foreach ($this->GetSourceVariableMap($sourceId) as $sourceVarId => $mappedTarget) {
            if ($mappedTarget === $targetKey) {
                return $sourceVarId;
            }
        }
        return 0;
    }

    private function FindSourceVariableByKeys(array $keys): int
    {
        $sourceId = $this->ReadPropertyInteger('SourceInstanceID');
        if ($sourceId <= 0 || !IPS_InstanceExists($sourceId)) {
            return 0;
        }
        $map = $this->GetSourceVariableMap($sourceId);
        foreach ($map as $sourceVarId => $mappedTarget) {
            $key = array_search($mappedTarget, self::IDENT_MAP, true);
            if ($key !== false) {
                $normalizedKey = preg_replace('/^z2m_/i', '', (string)$key) ?? (string)$key;
                if (in_array(strtolower($normalizedKey), $keys, true)) {
                    return $sourceVarId;
                }
            }
        }
        return 0;
    }

    private function ReadSourceValue(string $targetKey, mixed $default): mixed
    {
        $varId = $this->FindSourceVariableByTarget($targetKey);
        if ($varId <= 0 || !IPS_VariableExists($varId)) {
            return $default;
        }
        $val = GetValue($varId);
        if ($targetKey === 'LastSeen') {
            $ts = (int)$val;
            if ($ts > 9999999999) {
                $ts = (int)floor($ts / 1000);
            }
            return $ts;
        }
        return $val;
    }

    private function WriteToSourceVariable(int $varId, bool $value): void
    {
        $sourceId = $this->ReadPropertyInteger('SourceInstanceID');
        if ($sourceId <= 0 || !IPS_InstanceExists($sourceId)) {
            return;
        }

        $obj = IPS_GetObject($varId);
        $ident = (string)($obj['ObjectIdent'] ?? '');
        $var = IPS_GetVariable($varId);

        $cleanKey = strtolower(preg_replace('/^z2m_/i', '', $ident) ?? $ident);

        $payload = match ($var['VariableType']) {
            VARIABLETYPE_BOOLEAN => $value,
            VARIABLETYPE_INTEGER => $value ? 1 : 0,
            VARIABLETYPE_STRING  => match ($cleanKey) {
                'muted'                     => $value ? 'muted' : 'normal',
                'siren_for_automation_only' => $value ? 'alarm' : 'stop',
                default                     => $value ? 'ON' : 'OFF',
            },
            default => $value,
        };

        if ($ident !== '' && @IPS_RequestAction($sourceId, $ident, $payload) !== false) {
            return;
        }

        if (function_exists('Z2M_SendCommand')) {
            $jsonPayload = json_encode([$cleanKey => $payload], JSON_THROW_ON_ERROR);
            @Z2M_SendCommand($sourceId, $jsonPayload);
        }
    }

    private function EvaluateTriggers(bool $resetMuteOnTrigger): void
    {
        $triggered = false;
        foreach ($this->GetTriggerVariableIDs() as $varId) {
            if ($varId <= 0 || !IPS_VariableExists($varId)) {
                continue;
            }
            $val = GetValue($varId);
            if ((is_bool($val) && $val) || ((is_int($val) || is_float($val)) && $val > 0)) {
                $triggered = true;
                break;
            }
        }

        $this->WriteAttributeBoolean('ExternalTriggerActive', $triggered);
        if ($triggered && $resetMuteOnTrigger) {
            $this->WriteAttributeBoolean('ManualMuteActive', false);
        }
        $this->PushVisualizationUpdate();
    }

    /** @return int[] */
    private function GetTriggerVariableIDs(): array
    {
        $rows = json_decode($this->ReadPropertyString('TriggerVariables'), true);
        if (!is_array($rows)) {
            return [];
        }
        $ids = [];
        foreach ($rows as $row) {
            $id = (int)($row['VariableID'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    private function UnregisterAllMessages(): void
    {
        foreach ($this->GetMessageList() as $senderId => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage((int)$senderId, (int)$message);
            }
        }
    }

    private function PushVisualizationUpdate(): void
    {
        $mutedBySource = (string)$this->ReadSourceValue('Muted', 'normal') === 'muted'
            || (bool)$this->ReadSourceValue('TemporaryMute', false);
        $muted = $mutedBySource || $this->ReadAttributeBoolean('ManualMuteActive');

        $smoke = !$muted && (bool)$this->ReadSourceValue('Smoke', false);
        $external = !$muted && $this->ReadAttributeBoolean('ExternalTriggerActive');
        $test = !$muted && ((bool)$this->ReadSourceValue('Test', false) || $this->ReadAttributeBoolean('ManualTestActive'));

        $trouble = (bool)$this->ReadSourceValue('Trouble', false)
            || (bool)$this->ReadSourceValue('BatteryDefect', false)
            || (bool)$this->ReadSourceValue('Tamper', false);

        $statusText = 'Normal';
        $statusLevel = 'ok';
        if ($smoke || $external) {
            $statusText = $external ? 'ALARM (Trigger)' : 'RAUCHALARM';
            $statusLevel = 'alarm';
        } elseif ($test) {
            $statusText = 'TESTALARM';
            $statusLevel = 'test';
        } elseif ($trouble) {
            $statusText = 'STÖRUNG';
            $statusLevel = 'trouble';
        } elseif ($muted) {
            $statusText = 'STUMM';
            $statusLevel = 'ok';
        }

        $state = [
            'battery'       => (int)$this->ReadSourceValue('Battery', 0),
            'batteryLow'    => (bool)$this->ReadSourceValue('BatteryLow', false),
            'statusText'    => $statusText,
            'statusLevel'   => $statusLevel,
            'alarm'         => $smoke || $test || $external,
            'smokeLevel'    => number_format((float)$this->ReadSourceValue('SmokeLevel', 0.0), 2, '.', ''),
            'smokeUnit'     => (string)$this->ReadSourceValue('SmokeUnit', 'dB/m') ?: 'dB/m',
            'temperature'   => number_format((float)$this->ReadSourceValue('Temperature', 0.0), 2, '.', ''),
            'trouble'       => $trouble,
            'faultState'    => (string)$this->ReadSourceValue('FaultState', 'normal'),
            'muted'         => $muted ? 'muted' : 'normal',
            'temporaryMute' => $muted,
        ];

        $this->UpdateVisualizationValue(json_encode($state, JSON_THROW_ON_ERROR));
    }
}