; Own — Windows kurulum betiği (Inno Setup 6)
; Hazırlayan: Mehmet BALKAY
;
; Derleme: iscc /DVersion=x.y.z /DPublishDir=<dotnet publish çıktısı> own.iss
; Kullanıcı başına kurulur (yönetici yetkisi gerekmez): {localappdata}\Programs\Own
; Kullanıcı dosyaları (eşitleme klasörü) ve %LOCALAPPDATA%\Own (ayarlar, günlükler) kaldırmada silinmez.

#ifndef Version
  #define Version "0.0.0"
#endif
#ifndef PublishDir
  #define PublishDir "..\src\Own.App\bin\Release\net10.0-windows10.0.19041.0\win-x64\publish"
#endif
#ifndef OutputDir
  #define OutputDir "..\artifacts"
#endif

[Setup]
AppId={{6B0C2E4F-3F1A-4D7B-9E25-0A6F4C1D8B37}
AppName=Own
AppVersion={#Version}
AppVerName=Own {#Version}
AppPublisher=Own
VersionInfoVersion={#Version}
VersionInfoProductName=Own
DefaultDirName={localappdata}\Programs\Own
DisableDirPage=yes
DefaultGroupName=Own
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0.17763
OutputDir={#OutputDir}
OutputBaseFilename=Own-Setup-{#Version}
SetupIconFile=..\src\Own.App\Assets\own.ico
UninstallDisplayIcon={app}\Own.exe
UninstallDisplayName=Own
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
CloseApplications=yes
RestartApplications=no
ShowLanguageDialog=no

[Languages]
Name: "tr"; MessagesFile: "compiler:Languages\Turkish.isl"

[CustomMessages]
tr.AutoStartTask=Windows ile başlat
tr.AdditionalTasks=Ek seçenekler:
tr.LaunchOwn=Own'u başlat

[Tasks]
Name: "autostart"; Description: "{cm:AutoStartTask}"; GroupDescription: "{cm:AdditionalTasks}"

[Files]
Source: "{#PublishDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{userprograms}\Own"; Filename: "{app}\Own.exe"

[Registry]
; Uygulama ilk çalıştırmada bu değeri okuyup ayarına aktarır; ayarlardan sonradan değiştirilebilir.
Root: HKCU; Subkey: "Software\Microsoft\Windows\CurrentVersion\Run"; ValueType: string; ValueName: "Own"; \
  ValueData: """{app}\Own.exe"" --background"; Tasks: autostart; Flags: uninsdeletevalue

[Run]
; Etkileşimli kurulum: bitiş sayfasında "Own'u başlat".
Filename: "{app}\Own.exe"; Description: "{cm:LaunchOwn}"; Flags: nowait postinstall skipifsilent
; Sessiz kurulum (kendini güncelleme): yalnız /LAUNCHAFTER=1 verildiyse başlat.
Filename: "{app}\Own.exe"; Parameters: "--background --updated"; Flags: nowait; Check: LaunchAfter

[UninstallRun]
Filename: "{sys}\taskkill.exe"; Parameters: "/IM Own.exe /F"; Flags: runhidden waituntilterminated; RunOnceId: "StopOwn"
Filename: "{app}\Own.exe"; Parameters: "--unregister"; Flags: runhidden waituntilterminated; RunOnceId: "UnregisterOwn"

[UninstallDelete]
Type: filesandordirs; Name: "{app}"

[Code]
function LaunchAfter: Boolean;
begin
  Result := WizardSilent and (ExpandConstant('{param:LAUNCHAFTER|0}') = '1');
end;
