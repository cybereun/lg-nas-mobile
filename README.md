<div align="center">

# LG NAS Mobile (NC5 / N2R5DD2)

**구형 LG NAS를 안드로이드 스마트폰 · 갤럭시 탭 · 아이패드에서 초고속 개인 클라우드 앱처럼 사용하는 전용 모바일 웹앱(PWA) & 네이티브 Android 앱**

[![Developer](https://img.shields.io/badge/Developer-Lebi%20(@cybereun)-A50034?style=for-the-badge&logo=github&logoColor=white)](https://github.com/cybereun)
[![Backend](https://img.shields.io/badge/Backend-PHP%205.2.11%20Compatible-777BB4?style=for-the-badge&logo=php&logoColor=white)](#아키텍처-및-기술-스택)
[![Android](https://img.shields.io/badge/Android-SDK%2035%20Native%20APK-3DDC84?style=for-the-badge&logo=android&logoColor=white)](#안드로이드-전용-앱-apk-빌드)
[![License](https://img.shields.io/badge/License-MIT-334155?style=for-the-badge)](LICENSE)

</div>

---

## 👨‍💻 개발자 정보 및 연계 프로젝트

| 항목 | 내용 |
| :--- | :--- |
| **개발자** | **Lebi** ([@cybereun](https://github.com/cybereun)) |
| **저장소** | [https://github.com/cybereun/lg-nas-mobile](https://github.com/cybereun/lg-nas-mobile) |
| **Windows PC 가상 드라이브 앱** | [cybereun/lg-nas-drive](https://github.com/cybereun/lg-nas-drive) |
| **개인 통합 웹 플랫폼** | [cybereun/lebi-space](https://github.com/cybereun/lebi-space) |
| **라이선스** | MIT License |

---

## 💡 프로젝트 개요

구형 **LG NAS NC5 (`N2R5DD2`)**는 내장 Apache 2.2 + PHP 5.2.11 웹서버를 갖추고 있지만, 기본 제공 웹 UI는 2011년 IE 시대에 제작되어 모바일·태블릿에서 사실상 사용할 수 없습니다.

**LG NAS Mobile**은 구형 LG NAS의 웹 루트 하위(`/volume1/myweb/nas/`)에 직접 탑재되는 **초경량 PHP 5.2 호환 보안 백엔드 + 반응형 모바일/태블릿 UI + 네이티브 Android 앱(`.apk`)**으로, 외부 5G/LTE·카페 Wi-Fi에서도 **WireGuard VPN**을 통해 안전하고 쾌적하게 내 NAS의 사진·동영상·음악·문서를 관리할 수 있습니다.

---

## ✨ 주요 기능

### 1. 🔒 보안 우선 설계
- **실제 LG NAS 계정 실시간 인증**: 로컬 ProFTPD(`127.0.0.1:21`) 소켓 인증으로 로그인 (하드코딩된 비밀번호 없음)
- **비로그인 전면 차단**: 로그인 전 모든 파일 API 호출은 `HTTP 401 Unauthorized` 반환
- **다중 방어 계층**: HttpOnly 세션 쿠키, 모든 쓰기 작업 CSRF 토큰 검증, IP별 5회 로그인 실패 시 60초 잠금, `realpath()` 기반 `/mnt/disk/volume1`·`volume2` 경로 탈출 차단(`HTTP 403`)
- **안전 삭제 모드**: 파일 삭제 기능은 기본 비활성화(OFF)되며 설정에서 명시적으로 켠 뒤 2단계 확인을 거쳐야 실행

### 2. 📂 반응형 파일 · 미디어 탐색기
- **태블릿 · 스마트폰 자동 레이아웃**: 태블릿 가로 화면(좌측 고정 사이드바 + 그리드 뷰) / 스마트폰(터치 최적화 하단 탭바)
- **통합 폴더 탐색**: `volume1`과 `volume2`의 사용자 공유 폴더를 한눈에 탐색, 실시간 검색·종류별 필터(사진/동영상/음악/문서)·정렬·그리드/리스트 전환
- **🖼 사진 썸네일 & 라이트박스**: PHP GD 자동 썸네일 캐시 + **2슬롯 순차 로딩 큐**(구형 단일 코어 ARMv5 CPU 과부하 방지) + 이전/다음 전체화면 뷰어
- **🎬 동영상 · 🎵 음악 즉시 스트리밍**: HTTP `206 Partial Content` Range 스트리밍으로 대용량 MP4/MP3/FLAC 구간 탐색 지원
- **⬆ 대용량 멀티 파일 업로드**: 실시간 `%` 진행 막대 (LG NAS PHP 최대 2GB 업로드 지원)

### 3. 📊 충돌 없는 실시간 NAS 모니터링
- LG NAS 관리자 웹(포트 8000)의 단일 세션과 **전혀 충돌하지 않도록** Linux `/proc/stat`, `/proc/meminfo`, `/proc/uptime`, `disk_free_space()`를 직접 읽어 3초 주기로 CPU·메모리 스파크라인 그래프와 2-Bay 볼륨 용량을 실시간 표시합니다.

### 4. 📱 네이티브 Android 앱 (`LG_NAS_Mobile.apk`)
- 주소창·브라우저 하단 바 없는 100% 풀스크린 네이티브 앱 (`com.lebi.lgnasmobile`, ~45 KB 초경량)
- **2초 초고속 TCP 사전 검사 + 내부망/외부망 자동 전환** 및 **9초 무응답 워치독**(빈 흰 화면 프리징 차단)
- 안드로이드 네이티브 갤러리/다중 파일 업로드(`onShowFileChooser`), `DownloadManager` 알림바 다운로드, 원클릭 **WireGuard VPN 앱 열기** 및 주소 설정 UI 내장

---

## 🧩 아키텍처 및 기술 스택

| 구성요소 | 파일 | 역할 |
| :--- | :--- | :--- |
| **PHP 보안 API** | `api.php` | ProFTPD 인증, `session_write_close()` 락 해제, Range 스트리밍, GD 썸네일, gzip JSON, `/proc` 텔레메트리 |
| **Gzip 셸 로더** | `index.php` | `ob_gzhandler`로 `index.html`을 ~13 KB로 압축 전송 (모바일 5G 로딩 4배 가속) |
| **모바일/태블릿 UI** | `index.html`, `manifest.json`, `sw.js` | 제로 의존성 반응형 SPA, 2슬롯 썸네일 큐, 미디어 플레이어, XHR 업로드, 다크/라이트 모드 |
| **APK 배포 엔드포인트** | `download_apk.php` | `application/vnd.android.package-archive` 헤더로 모바일 브라우저 즉시 다운로드 지원 |
| **네이티브 Android 앱** | `android/src/.../MainActivity.java`, `android/build_apk.py` | Android SDK 35 + JDK 21 기반 제로-Gradle 초경량 APK 빌드 및 v2/v3 서명 |

---

## 📦 NAS 배포 및 안드로이드 앱 빌드 방법

### 1. LG NAS 웹서버 배포
`api.php`, `index.php`, `index.html`, `manifest.json`, `sw.js`, `download_apk.php`, `icon-192.png`, `icon-512.png` 파일을 LG NAS의 `/volume1/myweb/nas/` 폴더에 업로드합니다.
- 집 내부망 접속: `http://<NAS_내부_IP>/nas/` (예: `http://192.168.0.100/nas/`)

### 2. 안드로이드 전용 앱 (`.apk`) 직접 빌드
JDK 11+ 및 Android SDK(`platforms/android-35`, `build-tools/35.0.0`), Python Pillow가 설치된 PC에서 실행합니다.

```powershell
# (선택) 서명 키 비밀번호를 환경변수로 지정
$env:LGNAS_KS_PASS = "your-keystore-password"
$env:LGNAS_KEY_PASS = "your-key-password"

# 초경량 서명 APK 빌드 (Gradle 불필요)
python android/build_apk.py
```

생성된 `LG_NAS_Mobile.apk`를 `/volume1/myweb/nas/LG_NAS_Mobile.apk`에 함께 올리면 모바일 웹 화면의 **[⚙ 설정] → [📲 안드로이드 전용 앱 설치]** 버튼으로 바로 설치할 수 있습니다.

---

## 🔐 외부 접속 가이드 및 ipTIME WireGuard 실측 버그 주의사항

> [!WARNING]
> **⚠️ ipTIME 공유기(인텔 GRX350 칩셋, 예: `AX3004ITL`) WireGuard 서버 `0.1 Mbps` 속도 저하 버그 (최신 펌웨어 업그레이드 반영 후에도 재현됨)**
>
> - **실측 증상**: 기가비트(1000 Mbps) 인터넷 + LG NAS 내부망 실측 속도 `226.7 Mbps` 환경에서, 모바일 5G(SKT 등)로 ipTIME `AX3004ITL` 내장 WireGuard VPN 서버에 접속해 내부 NAS로 트래픽을 통과시키면 **실제 전송 속도가 `0.1 Mbps` (1 MB 수신에 86~134초 소요)** 수준으로 극심하게 저하되어 MP3(320 kbps)조차 실시간 재생이 불가능합니다.
> - **확인된 재현 조건**: 아래 모든 조치를 적용한 상태에서도 **동일하게 `0.1 Mbps` 버그가 지속**되는 것을 실측 확인했습니다.
>   - **공유기 최신 펌웨어 업그레이드 반영** 후 재부팅 (`15.05.6` → 최신 버전 업그레이드 포함)
>   - `VPN 내부 통신: NAT 켜짐` 적용
>   - 클라이언트 `MTU 1280` / `1200` 조정 및 `PersistentKeepalive = 25` 적용
>   - `QoS 동작 설정` 실행/중단 및 `스마트 QoS` 중단 테스트
>   - WireGuard UDP 포트 변경 (`4500` 등)
> - **권장 해결책**: 해당 모델(인텔 GRX350 칩셋 ipTIME)에서 **24시간 PC 전원 없이 외부 5G/노트북으로 실시간 스트리밍**을 사용하려면 내장 WireGuard와 QoS를 끄고 아래 **보안 강화 비표준 포트포워딩 방식**을 사용하는 것을 권장합니다. *(실측 결과 동일 5G 환경에서 `0.1 Mbps` → `7.1+ Mbps`, 1 MB 1.18초로 **114배 이상 개선** 및 MP3 즉시 실시간 스트리밍 정상 작동 확인)*

### 방법 1. 보안 강화 비표준 포트포워딩 (ipTIME WireGuard 버그 우회 · 24시간 초고속)
1. **ipTIME 설정**:
   - `[트래픽 관리 → QoS 설정]`: **`QoS 동작 설정: 중단`** *(기가비트 하드웨어 NAT 가속 복원)*
   - `[특수 기능 → DDNS 설정]`: 무료 DDNS 도메인 등록
   - `[고급 설정 → NAT/라우터 관리 → 포트포워드 설정]` → **`포트포워드 사용자 정의`** 규칙 **딱 1개만** 추가:
     - **프로토콜**: `TCP`
     - **내부 IP**: `<NAS_내부_IP>` (예: `192.168.0.100`)
     - **외부 포트**: 본인만 아는 **5자리 랜덤 포트** (예: `38491` — `80`, `8080` 등 흔한 포트 금지)
     - **내부 포트**: `80`
2. **필수 보안 4원칙**:
   - **❌ 절대 열지 말 것**: 관리자 웹(`8000`), FTP(`21`), SSH(`22`), SMB(`445`) 포트는 외부에 절대 개방하지 않습니다.
   - **🔑 강력한 비밀번호**: LG NAS 계정 비밀번호를 영문+숫자+특수문자 10자 이상으로 설정합니다.
   - **🛡 백엔드 자동 방어**: `api.php`가 비로그인 전면 `401` 차단, 로그인 5회 실패 시 **15분 잠금**, `realpath()` 경로 탈출 차단, CSRF 검증, 보안 헤더, `robots.txt` 크롤러 차단을 자동 적용합니다.
3. **모바일 · 외부 노트북 접속**:
   - **스마트폰/태블릿 (`LG NAS Mobile` 앱)**: `[⚙ 설정 → 내부/외부 주소 설정]`의 외부 주소에 `http://<DDNS>:<5자리포트>/nas/` 입력 → 집 Wi-Fi와 외부 5G 자동 전환
   - **외부 노트북**: 크롬/엣지에서 `http://<DDNS>:<5자리포트>/nas/` 1회 접속 후 **[앱으로 설치]**하면 바탕화면 아이콘 1번 클릭으로 바로 실행 *(ipTIME NAT 루프백 지원으로 집/외부 동일 아이콘 사용 가능)*

### 방법 2. 정상 지원 공유기에서의 WireGuard VPN 설정 (참고)
WireGuard 하드웨어/펌웨어 버그가 없는 공유기(또는 별도 VPN 서버)를 사용하는 경우 포트포워딩 없이 아래 설정으로 안전하게 접속할 수 있습니다.
1. `[VPN 설정 → WireGuard 서버 설정]`: **`VPN 내부 통신: NAT 켜짐`**, 기기별 피어 1개씩 개별 생성
2. 클라이언트 설정: `MTU = 1280` (또는 `1200`), `AllowedIPs = 192.168.0.0/24`, `PersistentKeepalive = 25`
3. 앱 하단 **[📊 NAS 상태 → ⚡ 1MB 속도 측정]**에서 정상 속도(수십 Mbps 이상)가 나오는지 반드시 실측 확인하세요.

---

## 📜 버전별 업데이트 내역 (Changelog)

### `v1.0.0` — LG NAS Mobile PWA 최초 개발 및 NAS 탑재
- **[신규]** PHP 5.2.11 호환 보안 API 백엔드(`api.php`) 구현: 로컬 ProFTPD(`127.0.0.1:21`) 실시간 인증, HttpOnly 세션, CSRF 토큰, 브루트포스 5회 잠금, `realpath()` 볼륨 샌드박스
- **[신규]** 반응형 모바일·태블릿 웹앱(`index.html`, `manifest.json`, `sw.js`) 구현: `volume1`/`volume2` 통합 탐색, 검색·필터·정렬, GD 사진 썸네일 및 라이트박스, HTTP `206` Range 동영상/음악 스트리밍, 최대 2GB 멀티 업로드, `/proc` 기반 무충돌 실시간 NAS 상태 그래프

### `v1.0.1` — 모바일 세션 락 해제 · 절대 경로 · 타임아웃 안전망
- **[수정]** PHP `session_start()` 파일 잠금으로 인한 모바일/설치형 웹앱 동시 요청 교착(프리징) 해결 → 모든 읽기 API(`me`, `ls`, `thumb`, `stream`, `stats`)에 인증 직후 `session_write_close()` 적용
- **[개선]** `manifest.json` 및 모든 프런트엔드 API 호출을 절대 경로(`/nas/...`)로 통일, `sw.js v2` 패스스루 전환, `AbortController` 기반 6~9초 요청 타임아웃 및 재시도 UI 추가
- **[수정]** 대시보드 링크(`Lebi SPACE`)가 새 탭(`/index.html`)으로 열리도록 수정해 모바일 앱 범위 이탈 프리징 방지

### `v1.0.2` — Gzip 압축 전송(4배 가속) & 로그인 안정화
- **[개선]** `index.php` 및 `api.php`에 `ob_gzhandler` gzip 압축 적용 → 초기 화면 전송 용량을 ~48 KB에서 ~13 KB로 약 4배 절감
- **[수정]** NAS HDD 절전 복귀 시 간헐적 로그인 401 오류 방지를 위해 `verify_nas_login` 소켓 타임아웃(8초) 및 1회 자동 재시도 추가

### `v1.1.0` — 네이티브 Android 전용 앱 (`LG_NAS_Mobile.apk`) 출시 & 썸네일 큐 최적화
- **[신규]** Android SDK 35 + JDK 21 기반 제로-Gradle 초경량 네이티브 앱(`android/src/.../MainActivity.java`, `build_apk.py`, `download_apk.php`) 구현
  - 2초 초고속 TCP 사전 검사(내부망 → 외부 예비 주소 자동 전환) 및 브랜드 로딩 스플래시
  - 9초 무응답 워치독(빈 흰 화면 차단) + 원클릭 `[🔄 다시 연결]`, `[🔑 WireGuard 열기]`, `[⚙ 주소 설정]` 복구 화면
  - Android 15 상단 상태바 여백(`fitsSystemWindows`), 네이티브 다중 파일 업로드 및 `DownloadManager` 다운로드, `@JavascriptInterface` 앱 내 설정 연동
- **[개선]** 사진 다량 폴더에서 구형 LG NAS 단일 코어 CPU 과부하를 방지하기 위해 **2슬롯 순차 썸네일 로딩 큐(`startThumbQueue`)** 도입
- **[문서]** ipTIME WireGuard VPN 실전 트러블슈팅(`NAT 켜짐`, `MTU 1280`, `QoS` 하드웨어 NAT 충돌 해결) 가이드 완비

### `v1.1.1` — Android WebView MP3/MP4 스트리밍 0:00 정지 버그 완전 해결
- **[수정]** Android WebView 내장 `<audio>`/`<video>` 미디어 엔진이 `HttpOnly` 세션 쿠키를 Range 스트리밍 요청에 누락시켜 `401 Unauthorized`로 `0:00 / 0:00` 정지되던 근본 원인 해결
  - 로그인/세션 확인(`login`/`me`) 시 세션 귀속 미디어 토큰(`mt`, 12시간 만료 · 로그아웃 시 즉시 폐기)을 발급하고, `stream`/`download`/`thumb` 요청이 `?mt=` 토큰으로 인증될 때는 PHP `session_start()`를 건너뛰어 세션 락과 불필요한 `Set-Cookie` 응답을 원천 차단
- **[수정]** 스트리밍 응답(`a=stream`)에서 한글 UTF-8 파일명이 담긴 `Content-Disposition` 헤더가 Android MediaPlayer 파싱 오류를 유발하던 문제 제거 (`download` 시에만 ASCII 폴백 + RFC 5987 `filename*=UTF-8''...` 적용)
- **[개선]** 바이너리 스트리밍 시작 전 PHP 출력 버퍼(`ob_end_clean`) 초기화, `HEAD` 및 접미사 Range(`bytes=-N`) 요청 지원, 미디어 플레이어 실시간 버퍼링/오류 상태 표시 및 창 닫기 시 오디오 백그라운드 누수 차단(`stopActiveMedia`)

### `v1.1.2` — 실시간 1 MB 네트워크 속도 진단 & 1 MB 분할 Range 스트리밍
- **[신규]** `api.php?a=speedtest` 엔드포인트 및 `[📊 NAS 상태]` 탭 내 **`⚡ 1MB 속도 측정`** 도구 추가 (Wi-Fi · 5G · VPN 실제 처리량 `Mbps` 즉시 진단)
- **[개선]** `api.php`에서 끝 범위가 비어 있는 스트리밍 요청(`Range: bytes=0-`)을 1 MB 단위로 분할 응답하여 모바일 동영상·음원 초기 응답 속도 향상
- **[개선]** `index.php`에 `Cache-Control: no-store, max-age=0` 강제 적용 및 메모리 버퍼 기반 폴백 오디오 재생(`loadAudioViaFetch`) 추가

### `v1.2.0` — 대기 0초 즉시 실시간 MP3 스트리밍 · 자동 연속재생 · 외부 접속 보안 강화
- **[개선]** MP3/오디오 기본 재생을 **즉시 실시간 스트리밍(`startRealtimeAudio`, 저장공간 0 MB)**으로 전환하고, 직접 스트리밍 오류/지연 시에만 자동으로 메모리 버퍼 모드로 폴백하는 이중 안전망 구현
- **[신규]** 오디오 재생 완료 시 폴더 내 다음 음악 파일로 자동 전환되는 **연속 재생(`playNextAudioIfAvailable`)** 추가
- **[보안]** 외부 비표준 포트포워딩 운영 환경을 고려해 로그인 5회 실패 시 잠금 시간을 **15분(900초)**으로 강화하고, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: no-referrer` 보안 헤더 및 검색엔진 차단용 `robots.txt` 추가
- **[문서]** ipTIME 공유기(인텔 GRX350 칩셋, `AX3004ITL`)에서 **최신 펌웨어 업그레이드 반영 후에도 재현되는 WireGuard `0.1 Mbps` 속도 저하 버그** 및 보안 강화 비표준 포트포워딩 우회 가이드 명시

---

## 📄 라이선스
본 프로젝트는 [MIT License](LICENSE)를 따릅니다.
