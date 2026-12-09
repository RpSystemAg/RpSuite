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
OutputBaseFilename=RpSuite-Upgrade-ProgramFiles-3.1.0.83-rebuilt.39
#else
AppId={{396781E3-2868-4A5D-ABDA-A3BE86726DB2}
AppName=RpSuite Local
DefaultDirName={%LOCALAPPDATA}\Programs\RpSuite Local
PrivilegesRequired=lowest
OutputBaseFilename=RpSuite-Setup-3.1.0.83-rebuilt.39
#endif
AppVersion=3.1.0.83-rebuilt.39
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
#ifdef SignedRelease
SignTool=RpSuiteSign
SignedUninstaller=yes
#endif

[Languages]
Name: "italian"; MessagesFile: "compiler:Languages\Italian.isl"
Name: "english"; MessagesFile: "compiler:Default.isl"

[Files]
Source: "Stop-RebuiltProcesses.ps1"; Flags: dontcopy
Source: "{#PayloadDir}\*"; DestDir: "{app}"; Excludes: "agent-config.json"; Flags: ignoreversion recursesubdirs createallsubdirs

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
  Result := (CompareText(ExtractFileName(Base), 'RpConnectorSystem') = 0) and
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
  if Result <> '' then Exit;
#endif
  ExtractTemporaryFile('Stop-RebuiltProcesses.ps1');
  Parameters := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' +
    ExpandConstant('{tmp}\Stop-RebuiltProcesses.ps1') + '" -InstallDir "' +
    ExpandConstant('{app}') + '"';
#ifdef LegacyUpgrade
  Parameters := Parameters + ' -LegacyUpgrade';
  if Repair then
    Parameters := Parameters + ' -LegacyRepair';
  PowerShell := ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe');
#else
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
      Result := 'RpSuite Local non si e'' arrestato correttamente. Nessun file sostituito.';
  if Result <> '' then Log(Result);
end;

#ifndef LegacyUpgrade
procedure RemoveRegistration(Key: String);
var
  Existing: String;
begin
  if RegQueryStringValue(HKCU32, Key, '', Existing) and
    (CompareText(Existing, OwnManifest) = 0) then
    RegDeleteValue(HKCU32, Key, '');
end;

procedure CurUninstallStepChanged(Step: TUninstallStep);
begin
  if Step = usUninstall then
  begin
    RemoveRegistration(ChromeHostKey);
    RemoveRegistration(EdgeHostKey);
  end;
end;
#endif
