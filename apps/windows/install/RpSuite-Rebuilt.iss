#ifndef PayloadDir
  #error "PayloadDir required"
#endif

[Setup]
#ifdef LegacyUpgrade
AppId={{2AFB069B-1D23-599C-B3AF-ED4F3C5498D6}
AppName=RpSuite
DefaultDirName={commonpf64}\RpSuite
DisableDirPage=yes
UsePreviousAppDir=no
PrivilegesRequired=admin
ArchitecturesInstallIn64BitMode=x64compatible
OutputBaseFilename=RpSuite-Upgrade-ProgramFiles-3.1.0.83-rebuilt.59
#else
AppId={{396781E3-2868-4A5D-ABDA-A3BE86726DB2}
AppName=RpSuite Local
DefaultDirName={%LOCALAPPDATA}\Programs\RpSuite Local
PrivilegesRequired=lowest
OutputBaseFilename=RpSuite-Setup-3.1.0.83-rebuilt.59
#endif
AppVersion=3.1.0.83-rebuilt.59
AppPublisher=RpSystem
DefaultGroupName=RpSuite
DisableProgramGroupPage=yes
ArchitecturesAllowed=x64compatible
SolidCompression=yes
Compression=lzma2
WizardStyle=modern
SetupIconFile={#PayloadDir}\RpSuite.ico
WizardSmallImageFile=RpSuite-Wizard.png
UninstallDisplayIcon={app}\RpSuite-Local.exe
VersionInfoVersion=3.1.0.83
VersionInfoCompany=RpSystem
CloseApplications=no
RestartApplications=no
SetupLogging=yes
UninstallLogging=yes
#ifdef SignedRelease
SignTool=RpSuiteSign
SignedUninstaller=yes
#endif

[Languages]
Name: "italian"; MessagesFile: "compiler:Languages\Italian.isl"
Name: "english"; MessagesFile: "compiler:Default.isl"

[Files]
#ifdef LegacyUpgrade
Source: "Stop-RebuiltProcesses.ps1"; Flags: dontcopy
#else
Source: "Stop-LocalLifecycle.ps1"; Flags: dontcopy
#endif
Source: "{#PayloadDir}\*"; DestDir: "{app}"; Excludes: "agent-config.json"; Flags: ignoreversion recursesubdirs createallsubdirs

#ifndef LegacyUpgrade
[UninstallDelete]
Type: filesandordirs; Name: "{app}\rp_local_agent\__pycache__"
Type: filesandordirs; Name: "{app}\runtime"
Type: filesandordirs; Name: "{app}\rp_local_agent"
Type: filesandordirs; Name: "{app}\native-host"
Type: filesandordirs; Name: "{app}\BrowserExtension"
Type: filesandordirs; Name: "{app}\Resources"
Type: dirifempty; Name: "{app}"
#endif

[Icons]
#ifndef LegacyUpgrade
Name: "{group}\RpSuite Local"; Filename: "{app}\RpSuite-Local.exe"; WorkingDir: "{app}"; IconFilename: "{app}\RpSuite-Local.exe"
#endif

[Registry]
#ifndef LegacyUpgrade
Root: HKCU32; Subkey: "Software\Google\Chrome\NativeMessagingHosts\com.rpsuite.browser_bridge"; ValueType: string; ValueData: "{app}\native-host\com.rpsuite.browser_bridge.json"; Check: RegisterChrome
Root: HKCU32; Subkey: "Software\Microsoft\Edge\NativeMessagingHosts\com.rpsuite.browser_bridge"; ValueType: string; ValueData: "{app}\native-host\com.rpsuite.browser_bridge.json"; Check: RegisterEdge
#endif

[Run]
Filename: "{app}\RpSuite-Local.exe"; Description: "Avvia RpSuite Local"; Flags: nowait postinstall skipifsilent runasoriginaluser

[Code]
#ifndef LegacyUpgrade
#include "RpSuiteLocalLifecycle.inc"
#endif
#ifdef LegacyUpgrade
const
  LegacyUninstallKey = 'Software\Microsoft\Windows\CurrentVersion\Uninstall\{2AFB069B-1D23-599C-B3AF-ED4F3C5498D6}_is1';

function LegacyInstallMatches(var Repair: Boolean): Boolean;
var
  InstallPath: String;
  ExpectedPath: String;
begin
  ExpectedPath := ExpandConstant('{commonpf64}\RpSuite');
  Result := False;
  Repair := False;
  if not IsAdminInstallMode then
    Log('RpSuite upgrade: administrative install mode required.')
  else if CompareText(ExpandConstant('{app}'), ExpectedPath) <> 0 then
    Log('RpSuite upgrade: destination differs from the Program Files installation.')
  else if RegQueryStringValue(HKLM64, LegacyUninstallKey, 'InstallLocation', InstallPath) and
    (CompareText(RemoveBackslashUnlessRoot(InstallPath), ExpectedPath) <> 0) then
    Log('RpSuite upgrade: the recorded install location differs from the Program Files installation.')
  else if not DirExists(ExpectedPath) then
    Log('RpSuite upgrade: machine-wide RpSuite registration was not found and the directory is absent.')
  else
  begin
    Repair := (InstallPath = '') or
      not FileExists(ExpandConstant('{app}\FILE-INTEGRITY.json')) or
      not FileExists(ExpandConstant('{app}\rp_local_agent\main.py'));
    if Repair then
      Log('RpSuite upgrade: verifying the identity of an incomplete installation before repair.');
    Result := True;
  end;
end;
#else
const
  ChromeHostKey = 'Software\Google\Chrome\NativeMessagingHosts\com.rpsuite.browser_bridge';
  EdgeHostKey = 'Software\Microsoft\Edge\NativeMessagingHosts\com.rpsuite.browser_bridge';
  AutorunKey = 'Software\Microsoft\Windows\CurrentVersion\Run';
  AutorunName = 'RpSuiteM11Local';

function AutorunRoot: Integer;
begin
  if IsWin64 then Result := HKCU64 else Result := HKCU32;
end;

function OwnAutorun: String;
begin
  Result := '"' + ExpandConstant('{app}\RpSuite-Local.exe') + '"';
end;

function AutorunConflict: Boolean;
var
  Existing: String;
  LegacyPath: String;
begin
  Result := False;
  if not RegValueExists(AutorunRoot, AutorunKey, AutorunName) then Exit;
  { Never overwrite a non-string value or an unrelated installation. }
  Result := True;
  if not RegQueryStringValue(AutorunRoot, AutorunKey, AutorunName, Existing) then Exit;
  if (Existing = '') or (CompareText(Existing, OwnAutorun) = 0) then
  begin
    Result := False;
    Exit;
  end;
  LegacyPath := ExpandConstant('{commonpf64}\RpSuite\RpSuite-Local.exe');
  { Only the exact historical path may be replaced, and only if absent. }
  Result := not ((CompareText(Existing, '"' + LegacyPath + '"') = 0) and
    not FileExists(LegacyPath));
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  Existing: String;
begin
  if CurStep <> ssPostInstall then Exit;
  { Recheck after file installation, in case another installation changed
    this user's registration. Do not silently report successful autostart. }
  if AutorunConflict then
    RaiseException('Registrazione avvio automatico RpSuite in conflitto con un altro percorso.');
  if not RegWriteStringValue(AutorunRoot, AutorunKey, AutorunName, OwnAutorun) then
    RaiseException('Scrittura avvio automatico RpSuite non riuscita.');
  if not RegQueryStringValue(AutorunRoot, AutorunKey, AutorunName, Existing) or
    (CompareText(Existing, OwnAutorun) <> 0) then
    RaiseException('Verifica avvio automatico RpSuite non riuscita.');
end;

procedure RemoveOwnAutorun;
var
  Existing: String;
begin
  if RegQueryStringValue(AutorunRoot, AutorunKey, AutorunName, Existing) and
    (CompareText(Existing, OwnAutorun) = 0) then
  begin
    if not RegDeleteValue(AutorunRoot, AutorunKey, AutorunName) then
      RaiseException('Rimozione avvio automatico RpSuite non riuscita.');
    if RegQueryStringValue(AutorunRoot, AutorunKey, AutorunName, Existing) and
      (CompareText(Existing, OwnAutorun) = 0) then
      RaiseException('Verifica rimozione avvio automatico RpSuite non riuscita.');
  end;
end;

function OwnManifest: String;
begin
  Result := ExpandConstant('{app}\native-host\com.rpsuite.browser_bridge.json');
end;

function DesktopManifest(Path: String): Boolean;
var
  Base: String;
  Manifest: AnsiString;
begin
  Base := ExtractFileDir(ExtractFileDir(ExtractFileDir(Path)));
  Result := ((CompareText(ExtractFileName(Base), 'RpConnectorSystem') = 0) or
    (CompareText(ExtractFileName(Base), 'RpSuite-RpConnectorSystem') = 0)) and
    (CompareText(Path, Base + '\Dipendenze\native-host\com.rpsuite.browser_bridge.json') = 0) and
    FileExists(Base + '\RpSuite-Local.exe') and
    FileExists(Base + '\Dipendenze\native-host\RpSuite-NativeHost.exe') and
    LoadStringFromFile(Path, Manifest) and
    (Pos('chrome-extension://ocpopmjnfhmpbijhghggejdohfakfkpg/', Manifest) > 0);
end;

function OtherRegistration(Root: Integer; Key: String): Boolean;
var
  Existing: String;
begin
  Result := RegQueryStringValue(Root, Key, '', Existing) and
    (Existing <> '') and FileExists(Existing) and
    (CompareText(Existing, OwnManifest) <> 0) and not DesktopManifest(Existing);
end;

function DesktopRegistration(Root: Integer; Key: String): Boolean;
var
  Existing: String;
begin
  Result := RegQueryStringValue(Root, Key, '', Existing) and DesktopManifest(Existing);
end;

function RegisterChrome: Boolean;
begin
  Result := not DesktopRegistration(HKCU32, ChromeHostKey) and
    (not IsWin64 or not DesktopRegistration(HKCU64, ChromeHostKey));
end;

function RegisterEdge: Boolean;
begin
  Result := not DesktopRegistration(HKCU32, EdgeHostKey) and
    (not IsWin64 or not DesktopRegistration(HKCU64, EdgeHostKey));
end;
#endif

function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  ExitCode: Integer;
  Parameters: String;
  PowerShell: String;
#ifdef LegacyUpgrade
  Repair: Boolean;
#endif
begin
  Result := '';
#ifdef LegacyUpgrade
  if not LegacyInstallMatches(Repair) then
  begin
    Result := 'Aggiornamento riservato a una installazione RpSuite registrata in Program Files.';
    Exit;
  end;
#else
  if OtherRegistration(HKCU32, ChromeHostKey) or OtherRegistration(HKCU32, EdgeHostKey) then
    Result := 'Esiste già una registrazione RpSuite in un altro percorso.';
  if IsWin64 and (OtherRegistration(HKCU64, ChromeHostKey) or OtherRegistration(HKCU64, EdgeHostKey)) then
    Result := 'Esiste già una registrazione RpSuite in un altro percorso.';
  if AutorunConflict then
    Result := 'Esiste già una registrazione di avvio automatico RpSuite in un altro percorso attivo o non riconosciuto.';
  if Result <> '' then Exit;
#endif
#ifdef LegacyUpgrade
  ExtractTemporaryFile('Stop-RebuiltProcesses.ps1');
  Parameters := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' +
    ExpandConstant('{tmp}\Stop-RebuiltProcesses.ps1') + '" -InstallDir "' +
    ExpandConstant('{app}') + '"';
  Parameters := Parameters + ' -LegacyUpgrade';
  if Repair then
    Parameters := Parameters + ' -LegacyRepair';
  PowerShell := ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe');
#else
  ExtractTemporaryFile('Stop-LocalLifecycle.ps1');
  Parameters := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' +
    ExpandConstant('{tmp}\Stop-LocalLifecycle.ps1') + '" -InstallDir "' +
    ExpandConstant('{app}') + '" -Mode Install';
  PowerShell := ExpandConstant('{sysnative}\WindowsPowerShell\v1.0\powershell.exe');
#endif
  if not ExecAndLogOutput(PowerShell, Parameters, '', SW_HIDE, ewWaitUntilTerminated, ExitCode, nil) then
  begin
    Log('RpSuite upgrade: could not launch the preflight process. ' + SysErrorMessage(ExitCode));
    Result := 'Impossibile avviare il controllo dei processi RpSuite.'
  end
  else if ExitCode <> 0 then
#ifdef LegacyUpgrade
    if Repair then
      Result := 'Impossibile verificare o arrestare l''installazione incompleta di RpSuite. Nessun file sostituito. Consulta il log del setup.'
    else
#endif
      Result := 'Arresto dei processi RpSuite non completato (codice ' + IntToStr(ExitCode) + '). Nessun file sostituito. Consulta il log del setup.';
  if Result <> '' then Log(Result);
end;

#ifndef LegacyUpgrade
procedure RemoveRegistration(Root: Integer; Key: String);
var
  Existing: String;
begin
  if RegQueryStringValue(Root, Key, '', Existing) and
    (CompareText(Existing, OwnManifest) = 0) then
  begin
    RegDeleteValue(Root, Key, '');
    RegDeleteKeyIfEmpty(Root, Key);
  end;
end;

procedure CurUninstallStepChanged(Step: TUninstallStep);
var
  ExitCode: Integer;
  Parameters: String;
  PowerShell: String;
  Helper: String;
  Purge: Boolean;
  I: Integer;
begin
  if Step = usUninstall then
  begin
    { This runs before Inno removes any runtime or manifest. The same helper
      is used by setup to recover old partial uninstalls. }
    Helper := ExpandConstant('{tmp}\RpSuite-Stop-LocalLifecycle.ps1');
    PowerShell := ExpandConstant('{sysnative}\WindowsPowerShell\v1.0\powershell.exe');
    Parameters := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' +
      Helper + '" -InstallDir "' + ExpandConstant('{app}') + '" -Mode Uninstall';
    Purge := False;
    for I := 1 to ParamCount do
      if CompareText(ParamStr(I), '/PURGELOCALSTATE') = 0 then Purge := True;
    if not UninstallSilent then
      Purge := Purge or (MsgBox('Rimuovere anche configurazione, associazione WordPress e stato locale condiviso con la versione portatile? I file del tuo spazio di lavoro saranno conservati.', mbConfirmation, MB_YESNO or MB_DEFBUTTON2) = IDYES);
    if Purge then Parameters := Parameters + ' -PurgeLocalState';
    { The uninstaller contains its own copy of the exact source script:
      it remains usable even if the installed helper or manifest was removed. }
    if not SaveStringToFile(Helper, EmbeddedLocalLifecycle(), False) then
    begin
      Log('RpSuite uninstall stopped: could not extract embedded lifecycle helper.');
      SuppressibleMsgBox('Impossibile estrarre il controllo arresto Local.', mbError, MB_OK, IDOK);
      Abort;
    end;
    try
      if not ExecAndLogOutput(PowerShell, Parameters, '', SW_HIDE, ewWaitUntilTerminated, ExitCode, nil) then
      begin
        Log('RpSuite uninstall stopped: cannot start lifecycle helper.');
        SuppressibleMsgBox('Impossibile avviare il controllo arresto Local: ' + SysErrorMessage(ExitCode), mbError, MB_OK, IDOK);
        Abort;
      end;
    finally
      DeleteFile(Helper);
    end;
    if ExitCode <> 0 then
    begin
      Log('RpSuite uninstall stopped: lifecycle helper failed.');
      SuppressibleMsgBox('Arresto Local non completato (codice ' + IntToStr(ExitCode) + '). Nessun file rimosso; consulta il log di disinstallazione.', mbError, MB_OK, IDOK);
      Abort;
    end;
    RemoveOwnAutorun;
    RemoveRegistration(HKCU32, ChromeHostKey);
    RemoveRegistration(HKCU32, EdgeHostKey);
    if IsWin64 then
    begin
      RemoveRegistration(HKCU64, ChromeHostKey);
      RemoveRegistration(HKCU64, EdgeHostKey);
    end;
  end;
end;
#endif
