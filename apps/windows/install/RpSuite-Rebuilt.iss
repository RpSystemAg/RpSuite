#ifndef PayloadDir
  #error "PayloadDir required"
#endif

[Setup]
AppId={{396781E3-2868-4A5D-ABDA-A3BE86726DB2}
AppName=RpSuite Local
AppVersion=3.1.0.83-rebuilt.27
AppPublisher=RpSuite
DefaultDirName={%LOCALAPPDATA}\Programs\RpSuite Local
DefaultGroupName=RpSuite
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
SolidCompression=yes
Compression=lzma2
WizardStyle=modern
SetupIconFile={#PayloadDir}\RpSuite.ico
OutputBaseFilename=RpSuite-Setup-3.1.0.83-rebuilt.27
UninstallDisplayIcon={app}\RpSuite-Local.exe
VersionInfoVersion=3.1.0.83
CloseApplications=no

[Languages]
Name: "italian"; MessagesFile: "compiler:Languages\Italian.isl"
Name: "english"; MessagesFile: "compiler:Default.isl"

[Files]
Source: "Stop-RebuiltProcesses.ps1"; Flags: dontcopy
Source: "{#PayloadDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{group}\RpSuite Local"; Filename: "{app}\RpSuite-Local.exe"; WorkingDir: "{app}"

[Registry]
Root: HKCU32; Subkey: "Software\Google\Chrome\NativeMessagingHosts\com.rpsuite.browser_bridge"; ValueType: string; ValueData: "{app}\native-host\com.rpsuite.browser_bridge.json"; Check: RegisterChrome
Root: HKCU32; Subkey: "Software\Microsoft\Edge\NativeMessagingHosts\com.rpsuite.browser_bridge"; ValueType: string; ValueData: "{app}\native-host\com.rpsuite.browser_bridge.json"; Check: RegisterEdge

[Run]
Filename: "{app}\RpSuite-Local.exe"; Description: "Avvia RpSuite Local"; Flags: nowait postinstall skipifsilent

[Code]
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

function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  ExitCode: Integer;
  Parameters: String;
begin
  Result := '';
  if OtherRegistration(HKCU32, ChromeHostKey) or OtherRegistration(HKCU32, EdgeHostKey) then
    Result := 'Esiste già una registrazione RpSuite in un altro percorso.';
  if IsWin64 and (OtherRegistration(HKCU64, ChromeHostKey) or OtherRegistration(HKCU64, EdgeHostKey)) then
    Result := 'Esiste già una registrazione RpSuite in un altro percorso.';
  if Result <> '' then Exit;
  ExtractTemporaryFile('Stop-RebuiltProcesses.ps1');
  Parameters := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' +
    ExpandConstant('{tmp}\Stop-RebuiltProcesses.ps1') + '" -InstallDir "' +
    ExpandConstant('{app}') + '"';
  if not ExecAndLogOutput(ExpandConstant('{sysnative}\WindowsPowerShell\v1.0\powershell.exe'),
    Parameters, '', SW_SHOWNORMAL, ewWaitUntilTerminated, ExitCode, nil) then
    Result := 'Impossibile avviare il controllo dei processi RpSuite.'
  else if ExitCode <> 0 then
    Result := 'RpSuite Local non si e'' arrestato correttamente. Nessun file sostituito.';
end;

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
