"""Zero-Gradle native Android APK builder using JDK 21 + Android SDK 35 (aapt2/javac/d8/zipalign/apksigner)."""

import os
import shutil
import subprocess
from pathlib import Path
from PIL import Image

PROJ_DIR = Path(__file__).resolve().parent.parent
ANDROID_DIR = PROJ_DIR / "android"
BUILD_ROOT = Path(os.environ.get("LOCALAPPDATA", str(Path.home()))) / "LGNasMobileBuild"
SDK = Path(os.environ.get("ANDROID_HOME") or (Path(os.environ.get("LOCALAPPDATA", str(Path.home()))) / "Android" / "Sdk"))
BT = SDK / "build-tools" / "35.0.0"
PLATFORM_JAR = SDK / "platforms" / "android-35" / "android.jar"
KS_PASS = os.environ.get("LGNAS_KS_PASS", "changeit-dev-key")
KEY_PASS = os.environ.get("LGNAS_KEY_PASS", KS_PASS)


def run(cmd, cwd=None):
    print(">>", " ".join(str(c) for c in cmd))
    subprocess.run([str(c) for c in cmd], cwd=cwd, check=True)


def main():
    work = BUILD_ROOT / "work"
    if work.exists():
        shutil.rmtree(work)
    res_dir = work / "res"
    gen_dir = work / "gen"
    obj_dir = work / "obj"
    dex_dir = work / "dex"
    compiled_dir = work / "compiled_res"
    for d in (res_dir, gen_dir, obj_dir, dex_dir, compiled_dir):
        d.mkdir(parents=True, exist_ok=True)

    # 1. Generate mipmap launcher icons from icon-512.png
    src_icon = Image.open(PROJ_DIR / "icon-512.png").convert("RGBA")
    for folder, sz in [
        ("mipmap-mdpi", 48),
        ("mipmap-hdpi", 72),
        ("mipmap-xhdpi", 96),
        ("mipmap-xxhdpi", 144),
        ("mipmap-xxxhdpi", 192),
    ]:
        out_dir = res_dir / folder
        out_dir.mkdir(parents=True, exist_ok=True)
        src_icon.resize((sz, sz), Image.Resampling.LANCZOS).save(out_dir / "ic_launcher.png")

    # 2. Compile resources with aapt2
    res_zip = compiled_dir / "res.zip"
    run([BT / "aapt2.exe", "compile", "--dir", res_dir, "-o", res_zip])

    # 3. Link manifest + resources -> unsigned base APK + R.java
    unaligned_apk = work / "app-unaligned.apk"
    run([
        BT / "aapt2.exe", "link",
        "-o", unaligned_apk,
        "-I", PLATFORM_JAR,
        "--manifest", ANDROID_DIR / "AndroidManifest.xml",
        "--java", gen_dir,
        "--auto-add-overlay",
        res_zip,
    ])

    # 4. Compile Java sources (target Java 11 bytecode for d8)
    java_files = list((ANDROID_DIR / "src").rglob("*.java")) + list(gen_dir.rglob("*.java"))
    run([
        "javac",
        "-source", "11",
        "-target", "11",
        "-encoding", "UTF-8",
        "-classpath", PLATFORM_JAR,
        "-d", obj_dir,
        *java_files,
    ])

    # 5. Convert .class -> classes.dex with d8
    class_files = list(obj_dir.rglob("*.class"))
    run([
        BT / "d8.bat",
        "--min-api", "26",
        "--lib", PLATFORM_JAR,
        "--output", dex_dir,
        *class_files,
    ])

    # 6. Inject classes.dex into APK (stored/deflated via Python zipfile cleanly)
    import zipfile
    with zipfile.ZipFile(unaligned_apk, "a", compression=zipfile.ZIP_DEFLATED) as zf:
        zf.write(dex_dir / "classes.dex", "classes.dex")

    # 7. Align APK
    aligned_apk = work / "app-aligned.apk"
    run([BT / "zipalign.exe", "-f", "-p", "4", unaligned_apk, aligned_apk])

    # 8. Create persistent signing keystore if missing
    keystore = BUILD_ROOT / "lgnas_mobile.keystore"
    if not keystore.exists():
        run([
            "keytool", "-genkeypair", "-v",
            "-keystore", keystore,
            "-alias", "lgnasmobile",
            "-keyalg", "RSA",
            "-keysize", "2048",
            "-validity", "10000",
            "-storepass", KS_PASS,
            "-keypass", KEY_PASS,
            "-dname", "CN=Lebi, OU=LG NAS Mobile, O=Lebi, L=Seoul, C=KR",
        ])

    # 9. Sign APK with apksigner (v1 + v2 + v3 schemes)
    final_local = BUILD_ROOT / "LG_NAS_Mobile.apk"
    run([
        BT / "apksigner.bat", "sign",
        "--ks", keystore,
        "--ks-key-alias", "lgnasmobile",
        "--ks-pass", f"pass:{KS_PASS}",
        "--key-pass", f"pass:{KEY_PASS}",
        "--out", final_local,
        aligned_apk,
    ])

    # Verify signature
    run([BT / "apksigner.bat", "verify", "--verbose", final_local])

    # Copy to project folder
    dest_proj = PROJ_DIR / "LG_NAS_Mobile.apk"
    shutil.copy2(final_local, dest_proj)
    print(f"\nSUCCESS! Signed APK ready: {dest_proj} ({dest_proj.stat().st_size:,} bytes)")


if __name__ == "__main__":
    main()
