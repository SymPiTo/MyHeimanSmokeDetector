<?php

declare(strict_types=1);

class HeimanRauchmelder extends IPSModuleStrict
{
    public function Create(): void
    {
        parent::Create();

        // Kachel-Visualisierung (HTML-SDK) aktivieren
        $this->SetVisualizationType(1);

        // Konfigurationseigenschaften
        $this->RegisterPropertyString('TriggerVariables', '[]');
        $this->RegisterPropertyInteger('TestCommandVariableID', 0);
        $this->RegisterPropertyInteger('MuteCommandVariableID', 0);
        $this->RegisterPropertyBoolean('MirrorTriggerToSmoke', true);

        // Interne Status-Attribute für die Kachel
        $this->RegisterAttributeBoolean('ExternalTriggerActive', false);
        $this->RegisterAttributeString('LastPayloadJson', '{}');

        // Eigene Profile anlegen (falls nicht vorhanden)
        $this->EnsureProfiles();

        // Alle Zigbee-Variablen registrieren
        $this->RegisterVariableBoolean('ACStatus', 'Netzstrom (AC)', '~Switch', 10);
        $this->RegisterVariableInteger('Battery', 'Batterie', '~Battery.100', 20);
        $this->RegisterVariableBoolean('BatteryDefect', 'Batteriedefekt', '~Alert', 30);
        $this->RegisterVariableBoolean('BatteryLow', 'Batterie schwach', '~Alert', 40);
        $this->RegisterVariableString('ChamberContamination', 'Kammerverschmutzung', '', 50);
        $this->RegisterVariableString('FaultState', 'Fehlerstatus', '', 60);
        $this->RegisterVariableBoolean('HeartbeatIndicator', 'Heartbeat-Indikator', '', 70);
        $this->RegisterVariableBoolean('Interconnectable', 'Vernetzbar', '', 80);
        $this->RegisterVariableInteger('LastSeen', 'Zuletzt gesehen', '~UnixTimestampMilliseconds', 90);
        $this->RegisterVariableString('LinkAvailable', 'Link verfügbar', '', 100);
        $this->RegisterVariableInteger('LinkQuality', 'Linkqualität (LQI)', '', 110);
        $this->RegisterVariableString('Muted', 'Stummgeschaltet', '', 120);
        $this->RegisterVariableBoolean('RestoreReports', 'Restore Reports', '', 130);
        $this->RegisterVariableString('SirenForAutomationOnly', 'Sirene (nur Automation)', '', 140);
        $this->RegisterVariableBoolean('Smoke', 'Rauch / Alarm', 'HM.Alarm', 150);
        $this->RegisterVariableFloat('SmokeLevel', 'Rauchpegel', 'HM.SmokeLevel', 160);
        $this->RegisterVariableString('SmokeUnit', 'Rauch-Einheit', '', 170);
        $this->RegisterVariableBoolean('SupervisionReports', 'Supervision Reports', '', 180);
        $this->RegisterVariableBoolean('Tamper', 'Sabotage (Tamper)', '~Alert', 190);
        $this->RegisterVariableFloat('Temperature', 'Temperatur', '~Temperature', 200);
        $this->RegisterVariableFloat('TemperatureOffset', 'Temperatur-Offset', '~Temperature', 210);
        $this->RegisterVariableBoolean('TemporaryMute', 'Temporär stumm', '', 220);
        $this->RegisterVariableBoolean('Test', 'Testalarm', 'HM.Alarm', 230);
        $this->RegisterVariableBoolean('Trouble', 'Störung (Trouble)', '~Alert', 240);

        // Zusatzvariable für externen Trigger-Status
        $this->RegisterVariableBoolean('ExternalTrigger', 'Externer Trigger', 'HM.Alarm', 250);

        // Aktionen für Kachel-Buttons aktivieren
        $this->EnableAction('Test');
        $this->EnableAction('MutedAction');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        // Bestehende Message-Registrierungen entfernen und neu setzen
        $this->UnregisterAllMessages();
        $triggerIds = $this->GetTriggerVariableIDs();
        foreach ($triggerIds as $varId) {
            if ($varId > 0 && IPS_VariableExists($varId)) {
                $this->RegisterMessage($varId, VM_UPDATE);
            }
        }

        // Initialen Trigger-Zustand prüfen
        $this->EvaluateTriggers();
        $this->PushVisualizationUpdate();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === VM_UPDATE && in_array($SenderID, $this->GetTriggerVariableIDs(), true)) {
            $this->EvaluateTriggers();
        }
    }

    public function GetVisualizationTile(): string
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        if ($html === false) {
            return '';
        }
        return $html;
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'Test':
            case 'TriggerTest':
                $this->TriggerTest();
                break;

            case 'Mute':
            case 'MutedAction':
                $this->MuteAlarm();
                break;

            case 'ResetTrigger':
                $this->ResetExternalTrigger();
                break;

            default:
                throw new Exception('Unbekannte Aktion: ' . $Ident);
        }
    }

    public function TriggerTest(): void
    {
        $this->SetValue('Test', true);

        $cmdVarId = $this->ReadPropertyInteger('TestCommandVariableID');
        if ($cmdVarId > 0 && IPS_VariableExists($cmdVarId)) {
            $this->SendCommandToVariable($cmdVarId, true);
        }

        $this->PushVisualizationUpdate();
    }

    public function MuteAlarm(): void
    {
        $this->WriteAttributeBoolean('ExternalTriggerActive', false);
        $this->SetValue('ExternalTrigger', false);
        $this->SetValue('Smoke', false);
        $this->SetValue('Test', false);
        $this->SetValue('TemporaryMute', true);
        $this->SetValue('Muted', 'muted');

        $cmdVarId = $this->ReadPropertyInteger('MuteCommandVariableID');
        if ($cmdVarId > 0 && IPS_VariableExists($cmdVarId)) {
            $this->SendCommandToVariable($cmdVarId, true);
        }

        $this->PushVisualizationUpdate();
    }

    public function ResetExternalTrigger(): void
    {
        $this->WriteAttributeBoolean('ExternalTriggerActive', false);
        $this->SetValue('ExternalTrigger', false);
        if ($this->ReadPropertyBoolean('MirrorTriggerToSmoke')) {
            $this->SetValue('Smoke', false);
        }
        $this->PushVisualizationUpdate();
    }

    /**
     * Aktualisiert alle Zigbee-Variablen aus einem JSON-Payload (z. B. Zigbee2MQTT / MQTT).
     */
    public function UpdateFromJson(string $JsonPayload): void
    {
        $data = json_decode($JsonPayload, true);
        if (!is_array($data)) {
            return;
        }

        $this->WriteAttributeString('LastPayloadJson', $JsonPayload);

        if (array_key_exists('ac_status', $data)) {
            $this->SetValue('ACStatus', (bool)$data['ac_status']);
        }
        if (array_key_exists('battery', $data)) {
            $this->SetValue('Battery', (int)$data['battery']);
        }
        if (array_key_exists('battery_defect', $data)) {
            $this->SetValue('BatteryDefect', (bool)$data['battery_defect']);
        }
        if (array_key_exists('battery_low', $data)) {
            $this->SetValue('BatteryLow', (bool)$data['battery_low']);
        }
        if (array_key_exists('chamber_contamination', $data)) {
            $this->SetValue('ChamberContamination', (string)$data['chamber_contamination']);
        }
        if (array_key_exists('fault_state', $data)) {
            $this->SetValue('FaultState', (string)$data['fault_state']);
        }
        if (array_key_exists('heartbeat_indicator', $data)) {
            $this->SetValue('HeartbeatIndicator', (bool)$data['heartbeat_indicator']);
        }
        if (array_key_exists('interconnectable', $data)) {
            $this->SetValue('Interconnectable', (bool)$data['interconnectable']);
        }
        if (array_key_exists('last_seen', $data)) {
            $this->SetValue('LastSeen', (int)$data['last_seen']);
        }
        if (array_key_exists('link_available', $data)) {
            $this->SetValue('LinkAvailable', (string)$data['link_available']);
        }
        if (array_key_exists('linkquality', $data)) {
            $this->SetValue('LinkQuality', (int)$data['linkquality']);
        }
        if (array_key_exists('muted', $data)) {
            $this->SetValue('Muted', (string)$data['muted']);
        }
        if (array_key_exists('restore_reports', $data)) {
            $this->SetValue('RestoreReports', (bool)$data['restore_reports']);
        }
        if (array_key_exists('siren_for_automation_only', $data)) {
            $this->SetValue('SirenForAutomationOnly', (string)$data['siren_for_automation_only']);
        }
        if (array_key_exists('smoke', $data)) {
            $this->SetValue('Smoke', (bool)$data['smoke']);
        }
        if (array_key_exists('smoke_level', $data)) {
            $this->SetValue('SmokeLevel', (float)$data['smoke_level']);
        }
        if (array_key_exists('smoke_unit', $data)) {
            $this->SetValue('SmokeUnit', (string)$data['smoke_unit']);
        }
        if (array_key_exists('supervision_reports', $data)) {
            $this->SetValue('SupervisionReports', (bool)$data['supervision_reports']);
        }
        if (array_key_exists('tamper', $data)) {
            $this->SetValue('Tamper', (bool)$data['tamper']);
        }
        if (array_key_exists('temperature', $data)) {
            $this->SetValue('Temperature', (float)$data['temperature']);
        }
        if (array_key_exists('temperature_offset', $data)) {
            $this->SetValue('TemperatureOffset', (float)$data['temperature_offset']);
        }
        if (array_key_exists('temporary_mute', $data)) {
            $this->SetValue('TemporaryMute', (bool)$data['temporary_mute']);
        }
        if (array_key_exists('test', $data)) {
            $this->SetValue('Test', (bool)$data['test']);
        }
        if (array_key_exists('trouble', $data)) {
            $this->SetValue('Trouble', (bool)$data['trouble']);
        }

        $this->PushVisualizationUpdate();
    }

    private function EvaluateTriggers(): void
    {
        $triggered = false;
        foreach ($this->GetTriggerVariableIDs() as $varId) {
            if ($varId <= 0 || !IPS_VariableExists($varId)) {
                continue;
            }
            $val = GetValue($varId);
            if (is_bool($val) && $val) {
                $triggered = true;
                break;
            }
            if ((is_int($val) || is_float($val)) && $val > 0) {
                $triggered = true;
                break;
            }
            if (is_string($val) && in_array(strtolower(trim($val)), ['1', 'true', 'on', 'alarm', 'smoke'], true)) {
                $triggered = true;
                break;
            }
        }

        $this->WriteAttributeBoolean('ExternalTriggerActive', $triggered);
        $this->SetValue('ExternalTrigger', $triggered);

        if ($triggered && $this->ReadPropertyBoolean('MirrorTriggerToSmoke')) {
            $this->SetValue('Smoke', true);
            $this->SetValue('Muted', 'normal');
            $this->SetValue('TemporaryMute', false);
        }

        $this->PushVisualizationUpdate();
    }

    /**
     * @return int[]
     */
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

    private function SendCommandToVariable(int $VariableID, bool $Value): void
    {
        $var = IPS_GetVariable($VariableID);
        $payload = match ($var['VariableType']) {
            VARIABLETYPE_BOOLEAN => $Value,
            VARIABLETYPE_INTEGER => $Value ? 1 : 0,
            VARIABLETYPE_STRING  => $Value ? 'ON' : 'OFF',
            default              => $Value,
        };
        @RequestAction($VariableID, $payload);
    }

    private function UnregisterAllMessages(): void
    {
        $list = $this->GetMessageList();
        foreach ($list as $senderId => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage((int)$senderId, (int)$message);
            }
        }
    }

    private function EnsureProfiles(): void
    {
        if (!IPS_VariableProfileExists('HM.Alarm')) {
            IPS_CreateVariableProfile('HM.Alarm', VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileAssociation('HM.Alarm', false, 'OK', '', 0x2E7D32);
            IPS_SetVariableProfileAssociation('HM.Alarm', true, 'ALARM', '', 0xC62828);
        }
        if (!IPS_VariableProfileExists('HM.SmokeLevel')) {
            IPS_CreateVariableProfile('HM.SmokeLevel', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileDigits('HM.SmokeLevel', 2);
            IPS_SetVariableProfileText('HM.SmokeLevel', '', ' dB/m');
        }
    }

    private function PushVisualizationUpdate(): void
    {
        $smoke = (bool)@$this->GetValue('Smoke');
        $test = (bool)@$this->GetValue('Test');
        $external = $this->ReadAttributeBoolean('ExternalTriggerActive');
        $trouble = (bool)@$this->GetValue('Trouble')
            || (bool)@$this->GetValue('BatteryDefect')
            || (bool)@$this->GetValue('Tamper');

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
        }

        $state = [
            'battery'        => (int)@$this->GetValue('Battery'),
            'batteryLow'     => (bool)@$this->GetValue('BatteryLow'),
            'statusText'     => $statusText,
            'statusLevel'    => $statusLevel,
            'alarm'          => $smoke || $test || $external,
            'smokeLevel'     => number_format((float)@$this->GetValue('SmokeLevel'), 2, '.', ''),
            'smokeUnit'      => (string)@$this->GetValue('SmokeUnit') ?: 'dB/m',
            'temperature'    => number_format((float)@$this->GetValue('Temperature'), 2, '.', ''),
            'trouble'        => $trouble,
            'faultState'     => (string)@$this->GetValue('FaultState'),
            'muted'          => (string)@$this->GetValue('Muted'),
            'temporaryMute'  => (bool)@$this->GetValue('TemporaryMute'),
            'linkQuality'    => (int)@$this->GetValue('LinkQuality'),
        ];

        $this->UpdateVisualizationValue(json_encode($state, JSON_THROW_ON_ERROR));
    }
}
