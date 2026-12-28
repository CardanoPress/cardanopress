// The gateway's rate limit is not published. These ask for less, and more slowly, than the lowest limit measured on it.
const ALLOWANCE = 30
const REFILL_MS = 1500

const NEAR_PX = 200
const DWELL_MS = 250

// How far from the screen a browser starts a lazy image. An estimate: it varies by browser and connection.
const PRELOAD_PX = 3000

/** The square a collection item reserves for its image, or null when the image is not one of the collection's. */
const reservedSquare = (image: HTMLImageElement): HTMLElement | null => {
    const item = image.closest('ul > li')
    const square = image.closest<HTMLElement>('[style*="padding-top"]')

    if (!item || !square || !item.contains(square) || '100%' !== square.style.paddingTop) {
        return null
    }

    const wrapper = Array.from(square.children).find((child) => child.contains(image))

    return wrapper && 'absolute' === getComputedStyle(wrapper).position ? square : null
}

/** Whether removing its `src` stops the image's request; one with other sources would load anyway. */
const canBeHeld = (image: HTMLImageElement): boolean =>
    'lazy' === image.loading && !image.complete && !image.matches('[srcset], picture > img')

/** Pixels between the box and the screen, above or below; 0 on the screen and for a box that is not rendered. */
const distanceFromScreen = (box: Element): number => {
    const { top, bottom } = box.getBoundingClientRect()

    return Math.max(0, -bottom, top - window.innerHeight)
}

/** Spaces out the collection's image requests to a rate-limited gateway. It never requests a failed image again. */
const paceCollectionImages = (gateway: string) => {
    const held = new Map<Element, () => void>()
    const dwelling = new Map<Element, number>()
    const line = new Set<Element>()
    let allowance = ALLOWANCE
    let refilledAt = performance.now()
    let releaseTimer = 0

    const releaseLine = () => {
        const now = performance.now()

        allowance = Math.min(ALLOWANCE, allowance + (now - refilledAt) / REFILL_MS)
        refilledAt = now
        clearTimeout(releaseTimer)

        for (const square of line) {
            if (allowance < 1) {
                releaseTimer = window.setTimeout(releaseLine, (1 - allowance) * REFILL_MS)

                return
            }

            allowance--
            observer.unobserve(square)
            line.delete(square)
            held.get(square)?.()
            held.delete(square)
        }
    }

    const observer = new IntersectionObserver(
        (entries) => {
            entries.forEach(({ isIntersecting, target }) => {
                clearTimeout(dwelling.get(target))
                line.delete(target)

                if (!isIntersecting || !held.has(target)) {
                    return
                }

                dwelling.set(
                    target,
                    window.setTimeout(() => {
                        line.add(target)
                        releaseLine()
                    }, DWELL_MS)
                )
            })
        },
        { rootMargin: `${NEAR_PX}px` }
    )

    const hold = (image: HTMLImageElement, square: Element) => {
        const source = image.getAttribute('src') as string
        const opacity = image.style.opacity

        // Without a source, browsers show the alternative text. Transparency hides it but keeps it for screen readers.
        image.style.opacity = '0'
        image.removeAttribute('src')
        held.set(square, () => {
            image.loading = 'eager'
            image.setAttribute('src', source)
            image.style.opacity = opacity
        })
        observer.observe(square)
    }

    const squares = new Set<Element>()
    const holdable: { image: HTMLImageElement; square: Element; distance: number }[] = []

    document.querySelectorAll<HTMLImageElement>('ul > li img').forEach((image) => {
        const square = image.src.startsWith(`${gateway}/`) ? reservedSquare(image) : null

        if (!square) {
            return
        }

        const distance = distanceFromScreen(square)

        if (canBeHeld(image) && distance > NEAR_PX && !squares.has(square)) {
            squares.add(square)
            holdable.push({ image, square, distance })
        } else {
            allowance = Math.max(0, allowance - 1)
        }
    })

    // The browser may have started the nearest ones already, so they stay with it while the allowance lasts.
    holdable.sort((a, b) => a.distance - b.distance)

    const leftToBrowser = Math.min(allowance, holdable.filter(({ distance }) => distance <= PRELOAD_PX).length)

    allowance -= leftToBrowser
    holdable.slice(leftToBrowser).forEach(({ image, square }) => hold(image, square))
}

const gateway = window.cardanoPress?.pacedGateway

if (gateway && 'IntersectionObserver' in window) {
    paceCollectionImages(gateway)
}

export {}
