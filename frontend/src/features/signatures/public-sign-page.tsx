import { useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { useMutation, useQuery } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { CheckCircle2, Eraser, FileSignature, Loader2, ShieldCheck, XCircle, Clock } from 'lucide-react'
import { api, getApiErrorMessage } from '@/lib/api'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Badge } from '@/components/ui/badge'

interface PublicSignaturePayload {
  uuid: string
  document_title: string
  document_summary: Array<{ label: string; value: string }>
  document_hash: string
  signer_name: string
  signer_role: string | null
  signature_slot_label?: string | null
  tenant_name: string | null
  status: 'pending' | 'signed' | 'expired' | 'cancelled'
  expires_at: string | null
  signed_at: string | null
}

export function PublicSignPage() {
  const { t } = useTranslation()
  const { token = '' } = useParams<{ token: string }>()
  const canvasRef = useRef<HTMLCanvasElement | null>(null)
  const isDrawingRef = useRef(false)
  const [hasStroke, setHasStroke] = useState(false)
  const [justSignedAt, setJustSignedAt] = useState<string | null>(null)

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['public-sign', token],
    queryFn: () => api.get<PublicSignaturePayload>(`public/sign/${token}`),
    enabled: Boolean(token),
    retry: false,
  })

  useEffect(() => {
    const canvas = canvasRef.current
    if (!canvas || data?.status !== 'pending' || justSignedAt) return

    const resize = () => {
      const rect = canvas.getBoundingClientRect()
      if (rect.width === 0 || rect.height === 0) return
      const dpr = Math.min(window.devicePixelRatio || 1, 2)
      canvas.width = Math.floor(rect.width * dpr)
      canvas.height = Math.floor(rect.height * dpr)
      const ctx = canvas.getContext('2d')
      if (ctx) {
        ctx.scale(dpr, dpr)
        ctx.lineCap = 'round'
        ctx.lineJoin = 'round'
        ctx.lineWidth = 2.6
        ctx.strokeStyle = '#0f172a'
      }
      setHasStroke(false)
    }

    resize()
    window.addEventListener('resize', resize)
    return () => window.removeEventListener('resize', resize)
  }, [data?.status, justSignedAt])

  const getPoint = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const rect = e.currentTarget.getBoundingClientRect()
    return {
      x: e.clientX - rect.left,
      y: e.clientY - rect.top,
    }
  }

  const handlePointerDown = (e: React.PointerEvent<HTMLCanvasElement>) => {
    const canvas = canvasRef.current
    const ctx = canvas?.getContext('2d')
    if (!canvas || !ctx) return
    e.currentTarget.setPointerCapture(e.pointerId)
    const pt = getPoint(e)
    ctx.beginPath()
    ctx.moveTo(pt.x, pt.y)
    isDrawingRef.current = true
  }

  const handlePointerMove = (e: React.PointerEvent<HTMLCanvasElement>) => {
    if (!isDrawingRef.current) return
    const ctx = canvasRef.current?.getContext('2d')
    if (!ctx) return
    const pt = getPoint(e)
    ctx.lineTo(pt.x, pt.y)
    ctx.stroke()
    if (!hasStroke) setHasStroke(true)
  }

  const handlePointerUp = () => {
    isDrawingRef.current = false
  }

  const clearCanvas = () => {
    const canvas = canvasRef.current
    const ctx = canvas?.getContext('2d')
    if (!canvas || !ctx) return
    ctx.clearRect(0, 0, canvas.width, canvas.height)
    setHasStroke(false)
  }

  const submitMutation = useMutation({
    mutationFn: async () => {
      const canvas = canvasRef.current
      if (!canvas) throw new Error(t('signatures.public.canvasUnavailable'))
      const signatureData = canvas.toDataURL('image/png')
      return api.post<{ uuid: string; status: string; signed_at: string }>(`public/sign/${token}`, {
        signature_data: signatureData,
      })
    },
    onSuccess: (res) => {
      setJustSignedAt(res.signed_at)
    },
  })

  if (isLoading) {
    return (
      <div className="flex min-h-dvh items-center justify-center bg-slate-50 p-4">
        <div className="flex flex-col items-center gap-3 text-slate-600 text-center">
          <Loader2 className="h-8 w-8 animate-spin text-primary" />
          <p className="text-sm font-medium">{t('signatures.public.loading')}</p>
        </div>
      </div>
    )
  }

  if (isError || !data) {
    return (
      <div className="flex min-h-dvh items-center justify-center bg-slate-50 p-4">
        <Card className="w-full max-w-md border-destructive/30">
          <CardHeader className="text-center">
            <XCircle className="mx-auto mb-2 h-10 w-10 text-destructive" />
            <CardTitle>{t('signatures.public.invalidTitle')}</CardTitle>
            <CardDescription>{getApiErrorMessage(error, t('signatures.public.invalidDesc'))}</CardDescription>
          </CardHeader>
        </Card>
      </div>
    )
  }

  if (justSignedAt || data.status === 'signed') {
    return (
      <div className="flex min-h-dvh items-center justify-center bg-slate-50 p-4">
        <Card className="w-full max-w-md border-emerald-200 bg-white shadow-sm">
          <CardHeader className="text-center">
            <CheckCircle2 className="mx-auto mb-2 h-12 w-12 text-emerald-600" />
            <CardTitle className="text-emerald-900">{t('signatures.public.signedTitle')}</CardTitle>
            <CardDescription>
              {t('signatures.public.signedDesc', { name: data.signer_name })}
            </CardDescription>
          </CardHeader>
          <CardContent className="space-y-2 text-center text-xs text-muted-foreground">
            <p>{data.document_title}</p>
            <p>{t('signatures.public.canClose')}</p>
          </CardContent>
        </Card>
      </div>
    )
  }

  if (data.status === 'expired' || data.status === 'cancelled') {
    return (
      <div className="flex min-h-dvh items-center justify-center bg-slate-50 p-4">
        <Card className="w-full max-w-md">
          <CardHeader className="text-center">
            <Clock className="mx-auto mb-2 h-10 w-10 text-amber-600" />
            <CardTitle>
              {data.status === 'expired'
                ? t('signatures.public.expiredTitle')
                : t('signatures.public.cancelledTitle')}
            </CardTitle>
            <CardDescription>
              {data.status === 'expired'
                ? t('signatures.public.expiredDesc')
                : t('signatures.public.cancelledDesc')}
            </CardDescription>
          </CardHeader>
        </Card>
      </div>
    )
  }

  return (
    <div className="min-h-dvh bg-slate-50 px-4 py-6">
      <div className="mx-auto max-w-lg space-y-4">
        <Card className="shadow-sm">
          <CardHeader className="pb-3">
            <div className="flex items-center justify-between gap-2">
              <Badge variant="outline" className="gap-1 text-xs">
                <FileSignature className="h-3.5 w-3.5" />
                {t('signatures.public.badge')}
              </Badge>
              {data.tenant_name && (
                <span className="text-xs font-medium text-muted-foreground">{data.tenant_name}</span>
              )}
            </div>
            <CardTitle className="pt-2 text-lg leading-snug">{data.document_title}</CardTitle>
            <CardDescription>
              {t('signatures.public.responsibleLabel')} <strong className="text-foreground">{data.signer_name}</strong>
              {data.signer_role ? ` (${data.signer_role})` : ''}
              {data.signature_slot_label ? (
                <span className="mt-1 block text-xs text-primary font-medium">
                  {t('signatures.public.positionLabel')} {data.signature_slot_label}
                </span>
              ) : null}
            </CardDescription>
          </CardHeader>

          {data.document_summary.length > 0 && (
            <CardContent className="space-y-2 border-t pt-3">
              {data.document_summary.map((row, idx) => (
                <div key={idx} className="flex items-center justify-between gap-4 text-sm">
                  <span className="text-muted-foreground">{row.label}</span>
                  <span className="text-right font-medium text-foreground">{row.value}</span>
                </div>
              ))}
              <div className="flex items-center gap-1.5 pt-2 text-[11px] text-muted-foreground">
                <ShieldCheck className="h-3.5 w-3.5 shrink-0 text-emerald-600" />
                <span className="truncate">{t('signatures.public.integrityPrefix')} {data.document_hash.slice(0, 18)}...</span>
              </div>
            </CardContent>
          )}
        </Card>

        <Card className="shadow-sm">
          <CardHeader className="pb-2">
            <div className="flex items-center justify-between">
              <CardTitle className="text-base">{t('signatures.public.drawTitle')}</CardTitle>
              <Button type="button" variant="ghost" size="sm" onClick={clearCanvas} disabled={!hasStroke || submitMutation.isPending}>
                <Eraser className="mr-1.5 h-4 w-4" />
                {t('signatures.public.clearBtn')}
              </Button>
            </div>
            <CardDescription>{t('signatures.public.drawDesc')}</CardDescription>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="overflow-hidden rounded-lg border-2 border-dashed border-slate-300 bg-white">
              <canvas
                ref={canvasRef}
                onPointerDown={handlePointerDown}
                onPointerMove={handlePointerMove}
                onPointerUp={handlePointerUp}
                onPointerCancel={handlePointerUp}
                className="h-52 w-full cursor-crosshair touch-none select-none"
              />
            </div>

            {submitMutation.isError && (
              <p className="text-sm text-destructive">
                {getApiErrorMessage(submitMutation.error, t('signatures.public.submitError'))}
              </p>
            )}

            <Button
              type="button"
              className="w-full py-6 text-base"
              disabled={!hasStroke || submitMutation.isPending}
              onClick={() => submitMutation.mutate()}
            >
              {submitMutation.isPending ? (
                <>
                  <Loader2 className="mr-2 h-5 w-5 animate-spin" />
                  {t('signatures.public.submitting')}
                </>
              ) : (
                <>
                  <CheckCircle2 className="mr-2 h-5 w-5" />
                  {t('signatures.public.confirmBtn')}
                </>
              )}
            </Button>
          </CardContent>
        </Card>
      </div>
    </div>
  )
}
