import { useEffect } from 'react'

export function usePageTitle(section: string | undefined) {
  useEffect(() => {
    if (section) document.title = 'NEXO | ' + section
  }, [section])
}
