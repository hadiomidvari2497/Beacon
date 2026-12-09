; Beacon Agent installer. Build: makensis -DVERSION=1.0.0 -DAGENT_EXE=path\beacon-agent.exe beacon-agent.nsi
Unicode true
ManifestDPIAware true
RequestExecutionLevel admin
SetCompressor /SOLID lzma

!ifndef VERSION
  !define VERSION "1.0.0"
!endif
!ifndef AGENT_EXE
  !define AGENT_EXE "..\dist\beacon-agent.exe"
!endif
!ifndef OUT_FILE
  !define OUT_FILE "..\dist\BeaconAgentSetup.exe"
!endif

!define APP_NAME "Beacon Agent"
!define UNINST_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\BeaconAgent"

Name "${APP_NAME}"
OutFile "${OUT_FILE}"
InstallDir "$PROGRAMFILES64\Beacon Agent"
InstallDirRegKey HKLM "${UNINST_KEY}" "InstallLocation"
BrandingText "Beacon Agent ${VERSION}"
ShowInstDetails show

VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "Beacon Agent"
VIAddVersionKey "FileDescription" "Beacon Agent setup"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "LegalCopyright" "Beacon"

!include "MUI2.nsh"
!include "nsDialogs.nsh"
!include "LogicLib.nsh"
!include "FileFunc.nsh"
!include "StrFunc.nsh"
!include "x64.nsh"
${StrStr}

!define MUI_ICON "beacon.ico"
!define MUI_UNICON "beacon.ico"
!define MUI_ABORTWARNING
!define MUI_LANGDLL_ALLLANGUAGES

Var Server
Var Pin
Var AuditChoice
Var ServerField
Var AuditBox
Var ExitCode

!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_LICENSE "$(LicenseFile)"
Page custom ServerPageCreate ServerPageLeave
!insertmacro MUI_PAGE_INSTFILES
!define MUI_FINISHPAGE_RUN
!define MUI_FINISHPAGE_RUN_TEXT "$(FinishOpen)"
!define MUI_FINISHPAGE_RUN_FUNCTION OpenBeacon
!insertmacro MUI_PAGE_FINISH

!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES

!insertmacro MUI_LANGUAGE "English"
!insertmacro MUI_LANGUAGE "Farsi"

LicenseLangString LicenseFile ${LANG_ENGLISH} "license-en.txt"
LicenseLangString LicenseFile ${LANG_FARSI} "license-fa.txt"

LangString ServerTitle ${LANG_ENGLISH} "Beacon server"
LangString ServerTitle ${LANG_FARSI} "سرور Beacon"
LangString ServerSub ${LANG_ENGLISH} "Enter the address of your Beacon server. Nothing else is needed."
LangString ServerSub ${LANG_FARSI} "آدرس سرور Beacon را وارد کنید. به چیز دیگری نیاز نیست."
LangString ServerLabel ${LANG_ENGLISH} "Server address (for example beacon.example.com or 192.168.1.10):"
LangString ServerLabel ${LANG_FARSI} "آدرس سرور (مثلاً beacon.example.com یا 192.168.1.10):"
LangString AuditLabel ${LANG_ENGLISH} "Turn on detailed Windows auditing (recommended). Lets Windows report who did each action."
LangString AuditLabel ${LANG_FARSI} "فعال‌سازی ثبت دقیق رویدادهای ویندوز (پیشنهاد می‌شود). مشخص می‌کند هر کار را چه کسی انجام داده است."
LangString NeedServer ${LANG_ENGLISH} "Please enter the server address."
LangString NeedServer ${LANG_FARSI} "لطفاً آدرس سرور را وارد کنید."
LangString Checking ${LANG_ENGLISH} "Checking the server..."
LangString Checking ${LANG_FARSI} "در حال بررسی سرور..."
LangString CannotReach ${LANG_ENGLISH} "Could not connect to the Beacon server:$\r$\n$\r$\n"
LangString CannotReach ${LANG_FARSI} "اتصال به سرور Beacon برقرار نشد:$\r$\n$\r$\n"
LangString CertAsk ${LANG_ENGLISH} "The server uses a certificate this computer does not trust (probably self-signed).$\r$\n$\r$\nFingerprint (SHA-256):$\r$\n"
LangString CertAsk ${LANG_FARSI} "سرور از گواهی‌ای استفاده می‌کند که این رایانه به آن اعتماد ندارد (احتمالاً self-signed).$\r$\n$\r$\nاثر انگشت (SHA-256):$\r$\n"
LangString CertAsk2 ${LANG_ENGLISH} "$\r$\n$\r$\nTrust this exact certificate? Only continue if it matches the one on your server."
LangString CertAsk2 ${LANG_FARSI} "$\r$\n$\r$\nبه همین گواهی اعتماد شود؟ فقط اگر با گواهی سرور شما یکی است ادامه دهید."
LangString HttpAsk ${LANG_ENGLISH} "The server does not answer on HTTPS but does answer on plain HTTP:$\r$\n"
LangString HttpAsk ${LANG_FARSI} "سرور روی HTTPS پاسخ نمی‌دهد ولی روی HTTP ساده پاسخ می‌دهد:$\r$\n"
LangString HttpAsk2 ${LANG_ENGLISH} "$\r$\n$\r$\nWith HTTP, the agent token and every log travel unencrypted on your network. Continue with HTTP anyway?"
LangString HttpAsk2 ${LANG_FARSI} "$\r$\n$\r$\nبا HTTP، توکن Agent و همه‌ی لاگ‌ها بدون رمزنگاری روی شبکه جابه‌جا می‌شوند. با HTTP ادامه می‌دهید؟"
LangString Failed ${LANG_ENGLISH} "Setup could not finish. Details are in the installation log above."
LangString Failed ${LANG_FARSI} "نصب کامل نشد. جزئیات در گزارش بالای همین پنجره است."
LangString FinishOpen ${LANG_ENGLISH} "Open Beacon to approve this computer"
LangString FinishOpen ${LANG_FARSI} "باز کردن Beacon برای تأیید این رایانه"
LangString Installing ${LANG_ENGLISH} "Installing and registering with the server..."
LangString Installing ${LANG_FARSI} "در حال نصب و ثبت در سرور..."

Function .onInit
  ${IfNot} ${RunningX64}
    MessageBox MB_OK|MB_ICONSTOP "Beacon Agent requires 64-bit Windows." /SD IDOK
    SetErrorLevel 3
    Abort
  ${EndIf}
  SetRegView 64
  !insertmacro MUI_LANGDLL_DISPLAY
  ${GetParameters} $R0
  ${GetOptions} $R0 "/SERVER=" $Server
  ${GetOptions} $R0 "/PIN=" $Pin
  StrCpy $AuditChoice ${BST_CHECKED}
  ${GetOptions} $R0 "/AUDIT=" $R1
  ${If} $R1 == "0"
    StrCpy $AuditChoice ${BST_UNCHECKED}
  ${EndIf}
  ${If} ${Silent}
    ${If} $Server == ""
      SetErrorLevel 2
      Abort
    ${EndIf}
  ${EndIf}
FunctionEnd

Function ServerPageCreate
  !insertmacro MUI_HEADER_TEXT "$(ServerTitle)" "$(ServerSub)"
  nsDialogs::Create 1018
  Pop $0
  ${NSD_CreateLabel} 0 4u 100% 20u "$(ServerLabel)"
  Pop $0
  ${NSD_CreateText} 0 28u 100% 14u "$Server"
  Pop $ServerField
  ${NSD_CreateCheckbox} 0 58u 100% 26u "$(AuditLabel)"
  Pop $AuditBox
  ${NSD_SetState} $AuditBox $AuditChoice
  nsDialogs::Show
FunctionEnd

Function ServerPageLeave
  ${NSD_GetText} $ServerField $Server
  ${NSD_GetState} $AuditBox $AuditChoice
  ${If} $Server == ""
    MessageBox MB_OK|MB_ICONEXCLAMATION "$(NeedServer)"
    Abort
  ${EndIf}
  InitPluginsDir
  File "/oname=$PLUGINSDIR\beacon-agent.exe" "${AGENT_EXE}"
  Call ProbeServer
FunctionEnd

; Checks the server; offers to trust a self-signed certificate once.
Function ProbeServer
  StrCpy $R2 ""
  ${If} $Pin != ""
    StrCpy $R2 ' --pin "$Pin"'
  ${EndIf}
  nsExec::ExecToStack '"$PLUGINSDIR\beacon-agent.exe" test-server --server "$Server"$R2'
  Pop $ExitCode
  Pop $R3
  ${If} $ExitCode == 0
    Return
  ${EndIf}
  ${If} $ExitCode == 20
    ${StrStr} $R4 $R3 "CERT_FINGERPRINT="
    StrCpy $R4 $R4 64 17
    ${If} ${Silent}
      Return
    ${EndIf}
    MessageBox MB_YESNO|MB_ICONQUESTION "$(CertAsk)$R4$(CertAsk2)" IDYES trust
    Abort
    trust:
    StrCpy $Pin $R4
    Return
  ${EndIf}
  ${If} $ExitCode == 25
    ${If} ${Silent}
      SetErrorLevel 25
      Abort
    ${EndIf}
    ${StrStr} $R4 $R3 "HTTP_FALLBACK="
    StrCpy $R4 $R4 "" 14
    trimloop:
    StrCpy $R6 $R4 1 -1
    ${If} $R6 == "$\r"
    ${OrIf} $R6 == "$\n"
    ${OrIf} $R6 == " "
      StrCpy $R4 $R4 -1
      Goto trimloop
    ${EndIf}
    MessageBox MB_YESNO|MB_ICONEXCLAMATION "$(HttpAsk)$R4$(HttpAsk2)" IDYES usehttp
    Abort
    usehttp:
    StrCpy $Server $R4
    Return
  ${EndIf}
  MessageBox MB_OK|MB_ICONSTOP "$(CannotReach)$R3"
  Abort
FunctionEnd

Section "Install"
  SetOutPath "$INSTDIR"
  DetailPrint "$(Installing)"
  File "${AGENT_EXE}"

  StrCpy $R2 ""
  ${If} $Pin != ""
    StrCpy $R2 ' --pin "$Pin"'
  ${EndIf}
  ${If} $AuditChoice == ${BST_CHECKED}
    StrCpy $R5 "true"
  ${Else}
    StrCpy $R5 "false"
  ${EndIf}

  nsExec::ExecToLog '"$INSTDIR\beacon-agent.exe" install --server "$Server"$R2 --audit=$R5'
  Pop $ExitCode
  ${If} $ExitCode != 0
    SetErrorLevel $ExitCode
    MessageBox MB_OK|MB_ICONSTOP "$(Failed)" /SD IDOK
    Abort
  ${EndIf}

  WriteUninstaller "$INSTDIR\Uninstall.exe"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayName" "${APP_NAME}"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKLM "${UNINST_KEY}" "Publisher" "Beacon"
  WriteRegStr HKLM "${UNINST_KEY}" "DisplayIcon" "$INSTDIR\beacon-agent.exe"
  WriteRegStr HKLM "${UNINST_KEY}" "InstallLocation" "$INSTDIR"
  WriteRegStr HKLM "${UNINST_KEY}" "UninstallString" '"$INSTDIR\Uninstall.exe"'
  WriteRegStr HKLM "${UNINST_KEY}" "QuietUninstallString" '"$INSTDIR\Uninstall.exe" /S'
  WriteRegDWORD HKLM "${UNINST_KEY}" "NoModify" 1
  WriteRegDWORD HKLM "${UNINST_KEY}" "NoRepair" 1
  ${GetSize} "$INSTDIR" "/S=0K" $0 $1 $2
  IntFmt $0 "0x%08X" $0
  WriteRegDWORD HKLM "${UNINST_KEY}" "EstimatedSize" "$0"
SectionEnd

Function OpenBeacon
  ${StrStr} $R0 $Server "://"
  ${If} $R0 == ""
    ExecShell "open" "https://$Server"
  ${Else}
    ExecShell "open" "$Server"
  ${EndIf}
FunctionEnd

Function un.onInit
  SetRegView 64
FunctionEnd

Section "Uninstall"
  nsExec::ExecToLog '"$INSTDIR\beacon-agent.exe" uninstall'
  Pop $0
  Delete "$INSTDIR\beacon-agent.exe"
  Delete "$INSTDIR\Uninstall.exe"
  RMDir "$INSTDIR"
  DeleteRegKey HKLM "${UNINST_KEY}"
SectionEnd
