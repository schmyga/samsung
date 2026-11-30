$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing
Add-Type -TypeDefinition @'
using System;
using System.Drawing;
using System.Drawing.Imaging;
using System.Runtime.InteropServices;

public static class LogoAlpha
{
    public static void Convert(string src, string dst)
    {
        using (var raw = new Bitmap(src))
        {
            int tw = 1920;
            int th = (int)Math.Round(raw.Height * (double)tw / raw.Width);
            var bmp = new Bitmap(tw, th, PixelFormat.Format24bppRgb);
            using (var g = Graphics.FromImage(bmp))
            {
                g.InterpolationMode = System.Drawing.Drawing2D.InterpolationMode.HighQualityBicubic;
                g.DrawImage(raw, 0, 0, tw, th);
            }
            int w = bmp.Width, h = bmp.Height;
            var rect = new Rectangle(0, 0, w, h);
            using (var outBmp = new Bitmap(w, h, PixelFormat.Format32bppArgb))
            {
                var sd = bmp.LockBits(rect, ImageLockMode.ReadOnly, PixelFormat.Format24bppRgb);
                var dd = outBmp.LockBits(rect, ImageLockMode.WriteOnly, PixelFormat.Format32bppArgb);
                int sstride = sd.Stride, dstride = dd.Stride;
                byte[] s = new byte[sstride * h];
                byte[] d = new byte[dstride * h];
                Marshal.Copy(sd.Scan0, s, 0, s.Length);
                for (int y = 0; y < h; y++)
                {
                    int so = y * sstride, dob = y * dstride;
                    for (int x = 0; x < w; x++)
                    {
                        int i = so + x * 3;
                        int b = s[i], g = s[i + 1], r = s[i + 2];
                        int diff = Math.Max(Math.Abs(r - 35), Math.Max(Math.Abs(g - 35), Math.Abs(b - 35)));
                        int a = diff < 5 ? 0 : Math.Min(255, diff * 10);
                        int di = dob + x * 4;
                        if (a == 0)
                        {
                            d[di] = 0; d[di + 1] = 0; d[di + 2] = 0; d[di + 3] = 0;
                        }
                        else
                        {
                            double k = 35.0 * (255 - a) / 255.0;
                            int rr = (int)((r - k) * 255.0 / a);
                            int gg = (int)((g - k) * 255.0 / a);
                            int bb = (int)((b - k) * 255.0 / a);
                            d[di] = (byte)Math.Min(255, Math.Max(0, bb));
                            d[di + 1] = (byte)Math.Min(255, Math.Max(0, gg));
                            d[di + 2] = (byte)Math.Min(255, Math.Max(0, rr));
                            d[di + 3] = (byte)a;
                        }
                    }
                }
                Marshal.Copy(d, 0, dd.Scan0, d.Length);
                bmp.UnlockBits(sd);
                outBmp.UnlockBits(dd);
                outBmp.Save(dst, ImageFormat.Png);
            }
            bmp.Dispose();
        }
    }
}
'@ -ReferencedAssemblies System.Drawing

$root = Split-Path -Parent $PSScriptRoot
$src = Join-Path $root 'images\splash-logo.jpg'
$dst = Join-Path $root 'images\splash-logo.png'
[LogoAlpha]::Convert($src, $dst)

# TECHNOLOGY растягиваем до ширины ANDROZON (1500 px по центру логотипа).
$b = [System.Drawing.Bitmap]::FromFile($dst)
if ($b.Width -ne 1920 -or $b.Height -ne 544) { throw 'unexpected logo size' }
$wide = New-Object System.Drawing.Bitmap 1920, 544, ([System.Drawing.Imaging.PixelFormat]::Format32bppArgb)
$g = [System.Drawing.Graphics]::FromImage($wide)
$g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
$g.DrawImage($b, 0, 0)
$g.CompositingMode = [System.Drawing.Drawing2D.CompositingMode]::SourceCopy
$g.FillRectangle([System.Drawing.Brushes]::Transparent, 0, 316, 1920, 109)
$g.CompositingMode = [System.Drawing.Drawing2D.CompositingMode]::SourceOver
$srcRect = New-Object System.Drawing.Rectangle 394, 316, 1129, 109
$dstRect = New-Object System.Drawing.Rectangle 210, 316, 1500, 109
$g.DrawImage($b, $dstRect, $srcRect, [System.Drawing.GraphicsUnit]::Pixel)
$g.Dispose()
$b.Dispose()
$wide.Save($dst, [System.Drawing.Imaging.ImageFormat]::Png)
$wide.Dispose()
Write-Output ("alpha logo: {0} ({1} bytes)" -f $dst, (Get-Item $dst).Length)
