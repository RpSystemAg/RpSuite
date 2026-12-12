#ifndef PayloadDir
  #error "PayloadDir required"
#endif
#ifndef OutputDir
  #error "OutputDir required"
#endif
#ifndef NativeHostSha256
  #error "NativeHostSha256 required"
#endif
#if !FileExists(AddBackslash(PayloadDir) + "BrowserExtension\manifest.json")
  #error "BrowserExtension payload missing"
#endif
#if !FileExists(AddBackslash(PayloadDir) + "native-host\rpsuite-browser-native-host-r76.exe")
  #error "Native Host payload missing"
#endif
#if !FileExists(AddBackslash(PayloadDir) + "runtime\windows-x64-3.15.2\python.exe")
  #error "Embedded Python payload missing"
#endif
#if !FileExists(AddBackslash(PayloadDir) + "Resources\RpSuite-WordPress.zip")
  #error "WordPress payload missing"
#endif

[Setup]
AppId={{2AFB069B-1D23-599C-B3AF-ED4F3C5498D6}
AppName=RpSuite
AppVersion=3.1.0.83
AppVerName=RpSuite 3.1.0.83
AppPublisher=RpSystem
DefaultDirName={autopf}\RpSuite
DisableDirPage=yes
DisableProgramGroupPage=yes
UsePreviousAppDir=yes
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
WizardStyle=modern
UninstallDisplayIcon={app}\RpSuite-Local.exe
OutputDir={#OutputDir}
OutputBaseFilename=RpSuite-Setup-3.1.0.83-CANDIDATE
Compression=lzma2
SolidCompression=yes
SetupIconFile={#PayloadDir}\RpSuite.ico
WizardSmallImageFile=RpSuite-Wizard.png
CloseApplications=yes
CloseApplicationsFilter=RpSuite-Local.exe,rpsuite-browser-native-host-r76.exe
RestartApplications=no
VersionInfoVersion=3.1.0.83
VersionInfoCompany=RpSystem
#ifdef SignedRelease
SignTool=RpSuiteSign
SignedUninstaller=yes
#endif

[Files]
Source: "{#PayloadDir}\*"; DestDir: "{app}"; Excludes: "agent-config.json,rpsuite-browser-native-host-r76.exe"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "{#PayloadDir}\agent-config.json"; DestDir: "{app}"; Flags: ignoreversion onlyifdoesntexist
Source: "{#PayloadDir}\native-host\rpsuite-browser-native-host-r76.exe"; DestDir: "{app}\native-host"; Flags: ignoreversion; Check: NeedsNativeHostUpdate

[Icons]
Name: "{commondesktop}\RpSuite"; Filename: "{app}\RpSuite-Local.exe"; WorkingDir: "{app}"

[Run]
Filename: "{sys}\WindowsPowerShell\v1.0\powershell.exe"; Parameters: "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File ""{app}\PostInstall-User-R90-R86-LOCAL.ps1"" -Mode SetupOnly -InstallDir ""{app}"""; Flags: runhidden waituntilterminated runasoriginaluser; StatusMsg: "Associazione Chrome e utente"

[Code]
function NeedsNativeHostUpdate: Boolean;
var
  HostFile: String;
begin
  HostFile := ExpandConstant('{app}\native-host\rpsuite-browser-native-host-r76.exe');
  Result := not FileExists(HostFile);
  if not Result then
    Result := CompareText(GetSHA256OfFile(HostFile), '{#NativeHostSha256}') <> 0;
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  ExitCode: Integer;
  Parameters: String;
begin
  if CurStep <> ssPostInstall then
    Exit;
  if not FileExists(ExpandConstant('{app}\BrowserExtension\manifest.json')) then
    RaiseException('Installazione RpSuite incompleta. Manifest Chrome mancante.');
  Parameters := '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' +
    ExpandConstant('{app}\Prepare-Installed-M11.ps1') + '" -InstallDir "' +
    ExpandConstant('{app}') + '"';
  if not Exec(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
      Parameters, '', SW_HIDE, ewWaitUntilTerminated, ExitCode) then
    RaiseException('Impossibile avviare la configurazione Native Host.');
  if ExitCode <> 0 then
    RaiseException('Configurazione Native Host non riuscita. Codice ' + IntToStr(ExitCode));
end;
